<?php

namespace App\Events\Order;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Đơn hàng vừa được tạo + đã commit DB. Listener sẽ dispatch các job nền:
 * compose ảnh, gen recognition artifacts, in hoá đơn, sync kế toán.
 */
class OrderCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Order $order
    ) {}
}
