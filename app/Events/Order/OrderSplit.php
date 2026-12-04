<?php

namespace App\Events\Order;

use App\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Đơn cha vừa được tách ra một đơn con. Listener có thể hook để
 * gửi thông báo, log audit, hoặc trigger workflow tuỳ chỉnh.
 */
class OrderSplit
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Order $parentOrder,
        public Order $childOrder,
    ) {}
}
