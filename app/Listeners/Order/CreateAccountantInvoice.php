<?php

namespace App\Listeners\Order;

use App\Events\Order\OrderStatusChanged;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Support\AccountantSyncMilestone;

class CreateAccountantInvoice
{
    /**
     * Khi đơn vào "Đang in" (`printed`) trở đi (`AccountantSyncMilestone::statuses()`) → báo kế toán
     * dựng Hoá đơn bán hàng (HD) từ SO. Không còn đòi đủ 100% sản phẩm đã xác nhận.
     *
     * Chỉ bắn 1 lần nhờ cờ `accountant_invoiced_at` trong job, nên các bước sau
     * (đã in, đang sản xuất, giao hàng...) tự skip. SO bắn cùng lúc bởi
     * `SyncCheckedOrder`; job HD tự chờ SO nếu chạy trước.
     */
    public function handle(OrderStatusChanged $event): void
    {
        if (! in_array($event->newStatus, AccountantSyncMilestone::statuses(), true)) {
            return;
        }

        CreateAccountantInvoiceJob::dispatch($event->order->id);
    }
}
