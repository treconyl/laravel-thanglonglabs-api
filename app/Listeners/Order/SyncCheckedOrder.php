<?php

namespace App\Listeners\Order;

use App\Events\Order\OrderStatusChanged;
use App\Jobs\SyncOrderToAccountantJob;
use App\Support\AccountantSyncMilestone;

class SyncCheckedOrder
{
    /**
     * Khi đơn vào "Đang in" (`printed`) trở đi → đẩy SO sang phần mềm kế toán
     * (mốc: `AccountantSyncMilestone::statuses()`).
     * Sync chỉ chạy 1 lần nhờ idempotent guard trong job + cờ `accountant_synced_at`,
     * nên các bước sau (delivering, delivered) sẽ tự skip.
     */
    public function handle(OrderStatusChanged $event): void
    {
        if (! in_array($event->newStatus, AccountantSyncMilestone::statuses(), true)) {
            return;
        }

        SyncOrderToAccountantJob::dispatch($event->order->id);
    }
}
