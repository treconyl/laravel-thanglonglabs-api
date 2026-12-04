<?php

namespace App\Services\Order;

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Observers\OrderObserver;
use Illuminate\Support\Facades\Auth;

/**
 * Đẩy đơn qua khâu sản xuất theo xác nhận của hai bộ phận, ĐI QUA TỪNG TRẠNG
 * THÁI MỘT — không bao giờ nhảy cóc.
 *
 * Mỗi bộ phận chỉ tích phần việc của mình, hệ thống suy ra mốc tương ứng:
 *
 *   - Đơn con ĐẦU TIÊN xác nhận In ấn hoặc CNC → 'in_production' (Đã in / Chuẩn bị SX),
 *     đi qua 'printed' (Đang in) để timeline đủ mốc
 *   - Tất cả đơn con đã xác nhận CNC           → 'produced'      (Đã sản xuất)
 *
 * Trước 21/08/2026 hàm cũ `maybeAdvanceToProduced()` gán thẳng 'produced', nên
 * đơn nhảy một phát từ 'Đang in' sang 'Đã sản xuất' và timeline mất trắng hai
 * mốc giữa. Đơn chỉ có MỘT đơn con càng lộ: một cú tích CNC vừa là "đầu tiên"
 * vừa là "cuối cùng", nên vẫn phải đi 'in_production' rồi mới tới 'produced'.
 */
class ProductionStatusSync
{
    /**
     * Đơn đã rời khâu sản xuất hoặc đã đóng — không đụng vào nữa.
     */
    private const FROZEN_STATUSES = [
        Order::STATUS_DELIVERING,
        Order::STATUS_DELIVERED,
        Order::STATUS_CANCELLED,
    ];

    /**
     * Đồng bộ trạng thái đơn theo xác nhận hiện tại của hai bộ phận.
     */
    public function sync(Order $order): void
    {
        $target = $this->targetStatus($order);

        if (! in_array($order->status, self::FROZEN_STATUSES, true) && $target !== null) {
            $this->walkTo($order, $target);
        }

        // Khi kết thúc đủ 100% sản phẩm ở các khâu sản xuất (target === STATUS_PRODUCED),
        // đảm bảo đơn được đồng bộ SO và phát hành HĐ sang kế toán (kể cả khi đơn đã ở
        // delivering/delivered trước lúc sản phẩm cuối cùng được xác nhận hoàn thành).
        if ($target === Order::STATUS_PRODUCED && $order->hasReachedDelivering()) {
            if ($order->accountant_synced_at === null) {
                SyncOrderToAccountantJob::dispatch($order->id);
            } elseif ($order->accountant_invoiced_at === null) {
                CreateAccountantInvoiceJob::dispatch($order->id);
            }
        }
    }

    /**
     * Mốc mà xác nhận của hai bộ phận đang chỉ tới; null nếu chưa tới mốc nào
     * (In ấn chưa tích đủ thì đơn còn nằm ở 'Đang in').
     */
    public function targetStatus(Order $order): ?string
    {
        $order->loadMissing('items');
        $items = $order->items;

        if ($items->isEmpty()) {
            return null;
        }

        // Nếu tất cả sản phẩm đều đã xác nhận CNC / hoàn thành -> Đã sản xuất
        if ($order->hasCompletedAllProductionItems()) {
            return Order::STATUS_PRODUCED;
        }

        // Nếu có ít nhất 1 sản phẩm đã in hoặc đang làm CNC -> Đang sản xuất
        if ($items->contains(fn ($item) => (bool) $item->cnc_confirmed_by || (bool) $item->print_confirmed_by || in_array($item->status, [OrderItem::STATUS_IN_PRODUCTION, OrderItem::STATUS_PRODUCED]))) {
            return Order::STATUS_IN_PRODUCTION;
        }

        return null;
    }

    /**
     * Đi từng bước tới $target theo Order::statusSequence(), mỗi bước ghi một
     * dòng order_status_logs. Chỉ tiến, không lùi.
     *
     * Khi phải đi nhiều bước trong cùng một thao tác thì CHỈ báo khách ở bước
     * cuối — bắn hai push cách nhau vài phần nghìn giây là phiền. Event
     * OrderStatusChanged (sync kế toán) vẫn chạy đủ mọi bước.
     *
     *
     * @param  string|null  $note  Ghi chú cho bước CUỐI (bước giữa dùng ghi chú chuẩn).
     * @return bool true nếu đã đi ít nhất một bước; false nếu $target không nằm
     *              phía trước trên luồng chính (lùi lại, đứng yên, hoặc trạng
     *              thái ngoài luồng như 'cancelled'), hoặc đơn đang chờ thanh toán
     *              trước khi sản xuất — nơi gọi tự xử lý tiếp.
     */
    public function walkTo(Order $order, string $target, ?string $note = null): bool
    {
        // Đơn chờ thanh toán không được tiến bước nào (quy tắc 2 + 3, 13/09/2026) — kể cả khi
        // app xưởng quét QR / xác nhận in. Nơi gọi nào biến `false` thành "đặt thẳng" thì phải
        // tự chặn trước (xem `Admin\OrderController::setStatus`).
        if ($order->requiresPaymentConfirmation()) {
            return false;
        }

        $sequence = Order::statusSequence();
        $from = array_search($order->status ?? Order::STATUS_CREATED, $sequence, true);
        $to = array_search($target, $sequence, true);

        if ($from === false || $to === false || $to <= $from) {
            return false;
        }

        $steps = array_slice($sequence, $from + 1, $to - $from);
        $lastIndex = count($steps) - 1;

        foreach ($steps as $index => $status) {
            $apply = function () use ($order, $status, $index, $lastIndex, $note): void {
                $stepNote = $index === $lastIndex && $note !== null ? $note : Order::getStatusNote($status);

                if (in_array($status, [Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)
                    && $this->autoConfirmRemainingItemsForDelivery($order)) {
                    $stepNote .= ' '.self::SYSTEM_CONFIRMED_NOTE;
                }

                $order->status = $status;
                $order->save();

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $status,
                    'user_id' => Auth::id(),
                    'note' => $stepNote,
                ]);
            };

            if ($index === $lastIndex) {
                $apply();
            } else {
                OrderObserver::withoutStatusNotifications($apply);
            }
        }

        return true;
    }

    /** Hậu tố ghi chú khi hệ thống (không có người đăng nhập) tự chốt sản phẩm còn lại lúc giao. */
    public const SYSTEM_CONFIRMED_NOTE = '(Hệ thống tự xác nhận hoàn thành các sản phẩm còn lại.)';

    /**
     * Khi đơn chuyển sang Đang giao (`delivering`) hoặc Đã giao (`delivered`),
     * đảm bảo 100% đơn con CỦA CHÍNH ĐƠN NÀY đều được xác nhận hoàn thành (`produced`).
     * Sản phẩm đã có `cnc_confirmed_by` giữ nguyên; sản phẩm chưa quét CNC được gán cho
     * người đang đăng nhập (không phải shipper). Không có ai (job hệ thống, shipper) thì
     * `cnc_confirmed_by` để null — không bao giờ gán cho một tài khoản cố định.
     *
     * @return bool true nếu đã chốt ít nhất một sản phẩm mà không có người thao tác
     */
    public function autoConfirmRemainingItemsForDelivery(Order $order): bool
    {
        $order->loadMissing('items');

        $authUser = Auth::user();
        $actorId = $authUser instanceof User && ! $authUser->isShipper() ? (int) $authUser->id : null;

        $systemConfirmed = false;
        $now = now();
        foreach ($order->items as $it) {
            if (! $it->cnc_confirmed_by || $it->status !== OrderItem::STATUS_PRODUCED) {
                if (! $it->cnc_confirmed_by) {
                    $it->cnc_confirmed_by = $actorId;
                    $it->cnc_confirmed_at = $it->cnc_confirmed_at ?? $now;
                }
                $it->status = OrderItem::STATUS_PRODUCED;
                $systemConfirmed = $systemConfirmed || ($actorId === null && $it->isDirty());
                $it->save();
            }
        }

        return $systemConfirmed;
    }
}
