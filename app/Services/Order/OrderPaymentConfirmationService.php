<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "[ĐÃ NHẬN TIỀN]" — nhân viên xác nhận khách đã thanh toán, cho phép sản xuất đơn của
 * khách thuộc diện "thanh toán trước khi sản xuất" (chính sách khách, chốt 13/09/2026).
 *
 * Luật khách chốt:
 *  - chỉ khi nhân viên xác nhận "Đã nhận tiền" đơn mới được sang "Đang in" (quy tắc 3);
 *  - xác nhận phải truy được NHÂN VIÊN + THỜI GIAN (quy tắc 5) — ghi ở HAI nơi: cột trên
 *    đơn (`payment_confirmed_by/at`, kèm hình thức/số tiền/ghi chú nếu có nhập) và một dòng
 *    timeline mang `user_id` của nhân viên;
 *  - đã nhận tiền thì KHÔNG bao giờ quay lại "chờ thanh toán": không có thao tác gỡ, và
 *    bấm lần hai là no-op — không ghi đè người/giờ của lần đầu.
 *
 * Nhả đơn đi qua `OrderConfirmationService` — đúng đường nút "Xác nhận xử lý ngay" của khách
 * dùng — nên phần cửa sổ sửa đơn còn lại (nếu có) bị bỏ: tiền đã thu theo đúng nội dung
 * này, khách sửa tiếp là lệch với số đã thu.
 */
class OrderPaymentConfirmationService
{
    /** Dòng timeline khi nhân viên bấm "Đã nhận tiền" — người bấm nằm ở `user_id`. */
    public const CONFIRMED_NOTE = 'Cửa hàng đã xác nhận nhận tiền — đơn được phép sản xuất.';

    public function __construct(protected OrderConfirmationService $confirmation) {}

    /**
     * @param  array{payment_method?: string|null, payment_amount?: int|null, payment_note?: string|null}  $details
     * @return array{ok: bool, message: string, order: Order}
     */
    public function confirm(Order $order, User $staff, array $details = []): array
    {
        [$ok, $message, $confirmedNow] = DB::transaction(function () use ($order, $staff, $details): array {
            // Khoá dòng: hai nhân viên bấm cùng lúc thì người sau thấy cờ đã bật và dừng,
            // không ghi đè người/giờ của người trước.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $locked->payment_required_before_production) {
                return [false, 'Đơn này không thuộc diện thanh toán trước khi sản xuất.', false];
            }

            if ($locked->payment_confirmed) {
                return [true, 'Đơn đã được xác nhận nhận tiền trước đó.', false];
            }

            if ($locked->status === Order::STATUS_CANCELLED) {
                return [false, 'Đơn đã huỷ — không xác nhận thanh toán được.', false];
            }

            $note = trim((string) ($details['payment_note'] ?? ''));

            // `forceFill`: các cột này CỐ Ý không nằm trong `Order::$fillable` — chỉ hàm này
            // được ghi.
            $locked->forceFill([
                'payment_confirmed' => true,
                'payment_confirmed_by' => $staff->id,
                'payment_confirmed_at' => now(),
                'payment_method' => $details['payment_method'] ?? null,
                'payment_amount' => isset($details['payment_amount']) ? (int) $details['payment_amount'] : null,
                'payment_note' => $note !== '' ? $note : null,
            ])->save();

            // `note` hiện trên timeline của CẢ khách lẫn nhân viên cửa hàng, mà nhân viên cửa
            // hàng không được thấy tiền (`FinanceVisibility`) ⇒ KHÔNG ghi số tiền vào đây.
            // Số tiền / hình thức nằm ở cột trên đơn, chỉ trả cho nhân sự nội bộ.
            OrderStatusLog::create([
                'order_id' => $locked->id,
                'status' => $locked->status,
                'user_id' => $staff->id,
                'note' => self::CONFIRMED_NOTE,
            ]);

            return [true, 'Đã xác nhận nhận tiền. Đơn được phép sản xuất.', true];
        });

        $order->refresh();

        if ($confirmedNow) {
            Log::info('[PaymentConfirm] Nhân viên xác nhận đã nhận tiền', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'staff_id' => $staff->id,
                'payment_method' => $order->payment_method,
                'payment_amount' => $order->payment_amount,
            ]);

            $message = $this->release($order) ?? $message;
            $order->refresh();
        }

        return ['ok' => $ok, 'message' => $message, 'order' => $order];
    }

    /**
     * Đưa đơn vừa nhận tiền vào sản xuất. Trả câu báo RIÊNG khi đơn chưa chạy được ngay
     * (`null` = dùng câu mặc định).
     */
    private function release(Order $order): ?string
    {
        // Đơn đã rời "Nhận in" từ trước (dữ liệu cũ, thao tác tay) — chỉ ghi nhận tiền.
        if ($order->status !== Order::STATUS_CREATED) {
            return null;
        }

        // Ảnh đã xử lý xong TRONG LÚC đơn còn chờ tiền (callback Workshop về và bị giữ lại —
        // xem `WorkshopCallbackController::markSuccess`). Callback đó không về lần hai.
        $imagesReady = OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('note', Order::PAYMENT_HOLD_READY_NOTE)
            ->exists();

        try {
            // `runNow`: chạy điểm vào xử lý ngay trong request — nhân viên đang nhìn màn hình,
            // response phải mang trạng thái mới. Job con (compose/recognition/phiếu) vẫn async.
            $this->confirmation->confirm($order, runNow: true);
        } catch (Throwable $exception) {
            // Tiền ĐÃ ghi nhận (transaction ở trên đã commit) — đừng để lỗi hàng đợi làm nhân
            // viên tưởng phải bấm lại.
            Log::error('[PaymentConfirm] Đã nhận tiền nhưng chưa đưa được đơn vào xử lý', [
                'order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);

            return 'Đã ghi nhận nhận tiền nhưng chưa đưa được đơn vào xử lý ('.$exception->getMessage().'). Bấm "Gửi lại xuống" để thử lại.';
        }

        if ($imagesReady) {
            $this->moveToPrinting($order->refresh());
        }

        return null;
    }

    /** Làm nốt bước callback Workshop đã bị giữ lại: "Nhận in" → "Đang in". */
    private function moveToPrinting(Order $order): void
    {
        $next = (string) config('services.workshop.success_status', Order::STATUS_PRINTING);

        if ($order->status !== Order::STATUS_CREATED || $next === '' || $next === Order::STATUS_CREATED) {
            return;
        }

        DB::transaction(function () use ($order, $next): void {
            $order->update(['status' => $next, 'fail_reason' => null]);

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $next,
                'note' => Order::getStatusNote($next),
            ]);
        });
    }
}
