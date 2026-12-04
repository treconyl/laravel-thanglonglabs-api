<?php

namespace App\Listeners\Order;

use App\Events\Order\OrderCreated;
use App\Jobs\Order\StartOrderProcessingJob;

class DispatchOrderCreationJobs
{
    public function handle(OrderCreated $event): void
    {
        $order = $event->order;

        // Xử lý (AI + in phiếu) bắt đầu NGAY khi tạo đơn, không chờ cửa sổ sửa đơn.
        // StartOrderProcessingJob tự chốt idempotent (ai_dispatched_at) nên confirmNow hay
        // xác nhận thanh toán chạy lại cũng chỉ xử lý đúng 1 lần.
        StartOrderProcessingJob::dispatch($order->id);
    }
}
