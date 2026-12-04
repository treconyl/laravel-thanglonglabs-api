<?php

namespace App\Services\Order;

use App\Jobs\Order\StartOrderProcessingJob;
use App\Models\Order;

/**
 * "Khách xác nhận, cho đơn chạy ngay" — MỘT bản dùng chung cho các đường vào:
 *
 *  - nút "Xác nhận xử lý ngay" trên web (`Modules/User/.../OrderController::confirmNow()`);
 *  - admin xác nhận hộ (`Modules/Admin/.../OrderController::confirmOnBehalf()`);
 *  - nhân viên bấm "[ĐÃ NHẬN TIỀN]" ở admin (`OrderPaymentConfirmationService`, 13/09/2026).
 *
 * Tách ra để các đường không lệch nhau về luật: đơn nào được xác nhận, và xác nhận
 * xong phải dọn những gì.
 */
class OrderConfirmationService
{
    /**
     * @param  bool  $runNow  `true` ⇒ `dispatchSync`: request web, khách đang nhìn màn hình
     *                        nên response phải mang trạng thái mới (job con
     *                        compose/recognition/receipt vẫn async).
     *                        `false` ⇒ xếp hàng đợi.
     * @return bool `false` ⇔ đơn không còn chờ (đã đẩy AI, hoặc không còn `created`)
     */
    public function confirm(Order $order, bool $runNow): bool
    {
        if ($order->status !== Order::STATUS_CREATED || $order->ai_dispatched_at !== null) {
            return false;
        }

        // Đơn còn chờ thanh toán trước khi sản xuất (chính sách khách, 13/09/2026): khách xác
        // nhận nội dung vẫn được ghi nhận, nhưng KHÔNG đẩy vào xử
        // lý — đơn chạy khi nhân viên bấm "Đã nhận tiền" (`OrderPaymentConfirmationService`
        // gọi lại chính hàm này). Có dispatch thì job cũng tự từ chối claim; chặn ở đây để
        // khỏi xếp một job chắc chắn no-op.
        if (! $order->requiresPaymentConfirmation()) {
            if ($runNow) {
                StartOrderProcessingJob::dispatchSync($order->id);
            } else {
                StartOrderProcessingJob::dispatch($order->id);
            }
        }

        return true;
    }
}
