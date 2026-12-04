<?php

namespace App\Listeners\Order;

use App\Events\Order\OrderStatusChanged;
use App\Jobs\CancelAccountantOrderJob;
use App\Models\Order;

class CancelAccountantOrder
{
    /**
     * An order that already has an SO in the accountant (`accountant_synced_at`) was cancelled
     * (customer, admin, or the admin-only force path): ask the accountant to cancel SO + draft HD.
     */
    public function handle(OrderStatusChanged $event): void
    {
        if ($event->newStatus !== Order::STATUS_CANCELLED || $event->order->accountant_synced_at === null) {
            return;
        }

        CancelAccountantOrderJob::dispatch($event->order->id);
    }
}
