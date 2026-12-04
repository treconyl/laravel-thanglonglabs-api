<?php

namespace App\Jobs\Order;

use App\Models\Order;
use App\Services\Order\FamiliarCarrierService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AutoAssignFamiliarCarrierJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public int $orderId,
    ) {}

    public function handle(FamiliarCarrierService $service): void
    {
        $order = Order::find($this->orderId);
        if (! $order || $order->status !== Order::STATUS_DELIVERING) {
            return;
        }

        $service->autoAssignForOrder($order);
    }
}
