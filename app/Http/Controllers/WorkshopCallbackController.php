<?php

namespace App\Http\Controllers;

use App\Http\Requests\Workshop\WorkshopCallbackRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Services\Order\ProductionStatusSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkshopCallbackController extends Controller
{
    public function store(WorkshopCallbackRequest $request): JsonResponse
    {
        $order = $this->resolveOrder($request);
        if (! $order) {
            // Race lành tính: đơn đã bị xoá/huỷ phía mình trong khi Workshop vẫn còn
            // hàng đợi xử lý cũ và bắn callback về. Không phải lỗi hệ thống nên chỉ
            // ghi WARNING (tránh báo động giả), vẫn trả "not found" cho Workshop.
            \Log::warning('[WorkshopCallback] Order not found (đã xoá trước khi callback về?)', [
                'order_id' => $request->input('order_id'),
                'order_code' => $request->input('order_code'),
            ]);

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        }

        $status = (string) $request->input('status', 'failed');
        $processed = (int) $request->input('processed', 0);
        $failed = (int) $request->input('failed', 0);
        $message = (string) $request->input('message', '');

        if ($status === 'success') {
            $this->markSuccess($order, $processed, $failed, $message);
        } else {
            $this->markFailed($order, $message);
        }

        return $this->apiResponse(true, 'Đã nhận phản hồi', [
            'order_id' => $order->id,
            'order_code' => $order->code,
        ]);
    }

    private function resolveOrder(WorkshopCallbackRequest $request): ?Order
    {
        $orderId = $request->input('order_id');
        if ($orderId) {
            return Order::query()->find($orderId);
        }

        $orderCode = (string) $request->input('order_code', '');
        if ($orderCode !== '') {
            return Order::query()->where('code', $orderCode)->first();
        }

        return null;
    }

    private function markSuccess(Order $order, int $processed, int $failed, string $message): void
    {
        if ($message === 'RESUMED_PRINTER_SYNC_DONE') {
            $nextStatusAfterResume = ($order->status === Order::STATUS_CREATED && ! $order->requiresPaymentConfirmation())
                ? (string) config('services.workshop.success_status', Order::STATUS_PRINTING)
                : $order->status;

            DB::transaction(function () use ($order, $nextStatusAfterResume) {
                $order->update([
                    'status' => $nextStatusAfterResume,
                    'cancel_reason' => null,
                    'fail_reason' => null,
                ]);

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $nextStatusAfterResume,
                    'note' => $order->requiresPaymentConfirmation()
                        ? Order::PAYMENT_HOLD_READY_NOTE
                        : 'Đã cập nhật xong file sửa đơn và tiếp tục in bình thường.',
                ]);
            });

            \Log::info('[WorkshopCallback] Đơn sửa đã đồng bộ xong file mới và gỡ cờ tạm dừng', [
                'order_code' => $order->code,
                'status' => $nextStatusAfterResume,
                'processed' => $processed,
            ]);

            return;
        }

        // Nếu đơn đang gắn cờ Tạm dừng (khách bấm Sửa Đơn) và đây chỉ là callback của tiến trình AI đợt cũ kết thúc,
        // TUYỆT ĐỐI KHÔNG gỡ cờ tạm dừng và không đổi trạng thái đơn; giữ nguyên cờ để khách sửa xong bấm Tiếp Tục.
        if ($order->isPausedOrder()) {
            \Log::info('[WorkshopCallback] Đơn đang tạm dừng sửa đơn, bỏ qua callback đợt AI cũ', [
                'order_code' => $order->code,
                'status' => $order->status,
                'message' => $message,
            ]);

            return;
        }

        $nextStatus = (string) config('services.workshop.success_status', Order::STATUS_PRINTING);

        if ($nextStatus === '' || $nextStatus === $order->status) {
            \Log::warning('[WorkshopCallback] Skip: nextStatus empty or same as current', [
                'order_code' => $order->code,
                'next_status' => $nextStatus,
                'current_status' => $order->status,
            ]);

            return;
        }

        if ($order->status !== Order::STATUS_CREATED) {
            \Log::warning('[WorkshopCallback] Skip: order not in CREATED status', [
                'order_code' => $order->code,
                'current_status' => $order->status,
                'expected_status' => Order::STATUS_CREATED,
            ]);

            return;
        }

        // Đơn còn CHỜ THANH TOÁN (chính sách "thanh toán trước khi sản xuất", 13/09/2026): ảnh
        // xử lý xong vẫn KHÔNG được sang "Đang in" (quy tắc 2 + 3). Chỉ ghi một dòng timeline
        // để "[ĐÃ NHẬN TIỀN]" biết ảnh đã sẵn sàng và làm nốt bước này — callback không về
        // lần hai (`OrderPaymentConfirmationService::release()`).
        //
        // Bình thường job xử lý AI không claim được đơn đang giữ nên không có callback nào;
        // nhánh này là lưới cho đơn đã lỡ được đẩy xuống xưởng bằng đường khác.
        if ($order->requiresPaymentConfirmation()) {
            \Log::info('[WorkshopCallback] Giữ ở "Nhận in": đơn chờ thanh toán trước khi sản xuất', [
                'order_code' => $order->code,
                'processed' => $processed,
                'failed' => $failed,
            ]);

            $this->noteHeldOrderReady($order);

            return;
        }

        // Ghi chi tiết kỹ thuật vào log cho ops. KHÔNG đưa vào `note` —
        // `note` hiển thị thẳng cho khách & shipper trên timeline đơn hàng.
        \Log::info('[WorkshopCallback] Xử lý ảnh hoàn tất', [
            'order_code' => $order->code,
            'processed' => $processed,
            'failed' => $failed,
            'upstream_message' => $message,
        ]);

        DB::transaction(function () use ($order, $nextStatus) {
            $order->update([
                'status' => $nextStatus,
                'fail_reason' => null,
            ]);

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $nextStatus,
                'note' => Order::getStatusNote($nextStatus),
            ]);

            // Khôi phục theo yêu cầu: Không xóa ảnh gốc và không đổi link sang -upscale.jpg
            // Ứng dụng Web / App Mobile chỉ cần hiển thị URL gốc ban đầu là đủ.
            // Component ở xưởng đã tự động nhận dạng file -upscale.jpg cục bộ.
        });
    }

    /**
     * Đơn chờ thanh toán mà xưởng báo ảnh đã sẵn sàng: không đổi trạng thái, chỉ ghi MỘT dòng
     * timeline để "[ĐÃ NHẬN TIỀN]" biết ảnh đã xong (`OrderPaymentConfirmationService::release()`).
     */
    private function noteHeldOrderReady(Order $order): void
    {
        if ($order->status !== Order::STATUS_CREATED) {
            return;
        }

        $alreadyNoted = OrderStatusLog::query()
            ->where('order_id', $order->id)
            ->where('note', Order::PAYMENT_HOLD_READY_NOTE)
            ->exists();

        if (! $alreadyNoted) {
            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => Order::STATUS_CREATED,
                'note' => Order::PAYMENT_HOLD_READY_NOTE,
            ]);
        }
    }

    /**
     * Ghép xong mâm in: gỡ cờ tạm dừng Sửa Đơn và đi TỪNG BƯỚC tới 'printed' (Đang in), để
     * `printing` vẫn có log + event (trừ vật tư). Trả true khi đơn đổi trạng thái.
     */
    private function moveToPrinted(Order $order): bool
    {
        if ($order->cancel_reason !== null && str_contains((string) $order->cancel_reason, '[TẠM DỪNG SỬA ĐƠN')) {
            $order->cancel_reason = null;
            $order->save();
        }

        return (new ProductionStatusSync)->walkTo($order, Order::STATUS_PRINTED, 'Đã ghép mâm in (_DONE), chuyển sang trạng thái Đang in');
    }

    private function markFailed(Order $order, string $message): void
    {
        if ($order->status !== Order::STATUS_CREATED) {
            \Log::warning('[WorkshopCallback] markFailed: order not in CREATED status', [
                'order_code' => $order->code,
                'current_status' => $order->status,
            ]);

            return;
        }

        // Lý do hiển thị cho khách luôn là tiếng Việt chuẩn; message gốc của
        // Workshop (thường tiếng Anh, kèm chi tiết kỹ thuật) chỉ nằm trong log.
        $reason = 'Workshop xử lý ảnh thất bại.';

        \Log::error('[WorkshopCallback] Order processing failed', [
            'order_code' => $order->code,
            'upstream_message' => $message,
        ]);

        DB::transaction(function () use ($order, $reason) {
            $order->update([
                'fail_reason' => $reason,
            ]);

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $order->status,
                'note' => $reason,
            ]);
        });

        // Kích hoạt chuông cảnh báo xưởng trên Web Admin
        try {
            $customerName = $order->customer_name ?: ($order->shop_name ?: 'Khách lẻ');
            $errorTitle = 'Lỗi xử lý Upscale AI';
            $errorMsg = ! empty($message) ? $message : 'AI không thể xử lý ảnh đơn này.';

            if (stripos($message, 'MemoryError') !== false || stripos($message, 'allocate') !== false) {
                $errorTitle = 'Tràn bộ nhớ RAM/VRAM khi Upscale';
                $errorMsg = 'Ảnh quá lớn, máy AI không đủ bộ nhớ để upscale. Cần bỏ qua upscale để in trực tiếp.';
            } elseif (stripos($message, 'UnidentifiedImage') !== false) {
                $errorTitle = 'Ảnh hỏng hoặc định dạng lạ';
                $errorMsg = 'File ảnh bị lỗi cấu trúc hoặc khách gửi file không hợp lệ. Cần kiểm tra lại ảnh gốc.';
            }

            DB::table('system_alerts')->updateOrInsert(
                [
                    'source' => 'AI_UPSCALE',
                    'order_code' => $order->code,
                    'status' => 'pending',
                ],
                [
                    'customer_name' => $customerName,
                    'severity' => 'warning',
                    'title' => $errorTitle,
                    'message' => $errorMsg,
                    'error_detail' => $message,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        } catch (\Throwable $e) {
            \Log::warning('[WorkshopCallback] Không thể ghi system_alert: '.$e->getMessage());
        }
    }

    /**
     * Nhận tín hiệu thư mục đơn/đơn con đã được đưa vào @GHÉP_KHUNG hoặc ghép xong (_DONE).
     * Chuyển trạng thái sản phẩm và đơn hàng tương ứng thành 'printed' (Đang in).
     */
    public function enterGhepKhung(Request $request): JsonResponse
    {
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token'));

        if ($expected === '' || ! hash_equals($expected, $token)) {
            // Not apiResponse(): it has no status-code argument and would answer 200.
            return response()->json(['status' => false, 'message' => 'Không có quyền truy cập'], 401);
        }

        $rawCodes = $request->input('order_codes', $request->input('order_code'));
        if (is_string($rawCodes)) {
            $codes = array_filter(array_map('trim', explode(',', $rawCodes)));
        } elseif (is_array($rawCodes)) {
            $codes = array_filter(array_map('trim', $rawCodes));
        } else {
            $codes = [];
        }

        if (empty($codes)) {
            return $this->apiResponse(false, 'Vui lòng cung cấp order_code hoặc order_codes');
        }

        $updatedOrdersCount = 0;
        $updatedItemsCount = 0;
        $processedCodes = [];

        foreach ($codes as $orderCode) {
            // 1. Nếu mã có dạng <mã đơn>-ITEM<id> (hỗ trợ cả mã cũ 26065U-ITEM123 và mã mới 261109-55-ITEM123)
            if (preg_match('/^(.+)-ITEM(\d+)$/i', $orderCode, $m)) {
                $itemId = (int) $m[2];
                $item = OrderItem::find($itemId);
                if ($item?->order?->requiresPaymentConfirmation()) {
                    $this->noteHeldOrderReady($item->order);

                    continue;
                }
                if ($item && in_array($item->status, [null, '', OrderItem::STATUS_CREATED, OrderItem::STATUS_PRINTING], true)) {
                    $item->status = OrderItem::STATUS_PRINTED; // 'printed' = "Đang in"
                    $item->save();
                    $updatedItemsCount++;
                }
                if ($item && $item->order) {
                    $updatedOrdersCount += (int) $this->moveToPrinted($item->order);
                }
                $processedCodes[] = $orderCode;

                continue;
            }

            // 2. Tìm theo mã đơn gốc hoặc trích xuất từ tên thư mục
            $order = Order::where('code', $orderCode)->first();
            if (! $order && preg_match('/^(.+)-(\d+)$/i', $orderCode, $m)) {
                $order = Order::where('code', $m[1])->first();
            }
            if (! $order && preg_match('/\b(26\d{2,4}[A-Z0-9]{1,4})\b/i', $orderCode, $m)) {
                $order = Order::where('code', strtoupper($m[1]))->first();
            }

            if ($order?->requiresPaymentConfirmation()) {
                $this->noteHeldOrderReady($order);

                continue;
            }

            if ($order) {
                $itemsUpdated = $order->items()
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhereIn('status', [OrderItem::STATUS_CREATED, OrderItem::STATUS_PRINTING]);
                    })
                    ->update(['status' => OrderItem::STATUS_PRINTED]);
                $updatedItemsCount += $itemsUpdated;

                $updatedOrdersCount += (int) $this->moveToPrinted($order);
                $processedCodes[] = $order->code;
            }
        }

        \Log::info('[WorkshopCallback] Ghép xong mâm in (_DONE): cập nhật '.count($processedCodes)." đơn sang 'printed' (Đang in)", [
            'codes' => $processedCodes,
            'updated_orders' => $updatedOrdersCount,
            'updated_items' => $updatedItemsCount,
        ]);

        return $this->apiResponse(true, "Đã cập nhật {$updatedOrdersCount} đơn hàng ({$updatedItemsCount} sản phẩm) sang trạng thái Đang in.", [
            'processed_codes' => $processedCodes,
            'updated_orders' => $updatedOrdersCount,
            'updated_items' => $updatedItemsCount,
        ]);
    }
}
