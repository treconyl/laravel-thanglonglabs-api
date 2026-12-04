<?php

namespace App\Listeners\Material;

use App\Events\Order\OrderStatusChanged;
use App\Models\Order;
use App\Services\Material\MaterialConsumptionService;
use Illuminate\Support\Facades\Log;

class ProcessMaterialConsumptionOnStatusChanged
{
    public function __construct(
        protected MaterialConsumptionService $consumptionService
    ) {}

    public function handle(OrderStatusChanged $event): void
    {
        $order = $event->order;
        $newStatus = $event->newStatus;
        $oldStatus = $event->previousStatus;

        try {
            // Deduct stock when the order enters printing ("Chuẩn bị in") or delivered; the service skips orders already deducted.
            if ($newStatus === Order::STATUS_PRINTING || $newStatus === Order::STATUS_DELIVERED) {
                Log::info("ProcessMaterialConsumptionOnStatusChanged: Đơn #{$order->code} chuyển sang {$newStatus} -> Bắt đầu trừ kho.");
                $this->consumptionService->processActualConsumption($order);
            }

            // Yêu cầu 11: Nếu đơn hàng bị huỷ sau khi đã trừ kho, hoàn trả vật tư vào kho
            if ($newStatus === Order::STATUS_CANCELLED) {
                Log::info("ProcessMaterialConsumptionOnStatusChanged: Đơn #{$order->code} bị HUỶ -> Bắt đầu hoàn trả kho.");
                $this->consumptionService->processOrderCancellation($order);
            }
        } catch (\Throwable $e) {
            // Stock must not block the status change, but a skipped deduction/refund needs its trace to be fixed by hand.
            Log::error("ProcessMaterialConsumptionOnStatusChanged error for Order #{$order->code}: ".$e->getMessage(), ['order_id' => $order->id, 'new_status' => $newStatus, 'exception' => $e]);
        }
    }
}
