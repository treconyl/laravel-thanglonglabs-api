<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class OrderPolicy
{
    use HandlesAuthorization;

    /**
     * Staff/admin có toàn quyền (bypass tất cả check khác).
     */
    public function before(User $user, string $ability): ?bool
    {
        // Shipper KHÔNG được bypass: phải rơi xuống từng method để bị từ chối các
        // quyền sửa / huỷ / xoá đơn (chỉ được thao tác ở khâu giao hàng).
        if ($user->isShipper()) {
            return null;
        }

        if ($user->is_staff === User::IS_STAFF) {
            return true;
        }

        return null;
    }

    /**
     * Customer chỉ xem order của mình hoặc của team member.
     */
    public function view(User $user, Order $order): bool
    {
        $visibleIds = $user->visibleOrderUserIds();

        return $visibleIds === null || in_array((int) $order->user_id, $visibleIds, true);
    }

    /**
     * Customer được tạo đơn (cho tài khoản của mình).
     */
    public function create(User $user): bool
    {
        // Shipper không được tạo đơn.
        if ($user->isShipper()) {
            return false;
        }

        return true;
    }

    /**
     * Customer chỉ update đơn của chính mình khi `Order::isEditable()`.
     */
    public function update(User $user, Order $order): bool
    {
        if ((int) $order->user_id !== (int) $user->id) {
            return false;
        }

        return $order->isEditable();
    }

    /**
     * Mặc định không cho customer xoá đơn.
     */
    public function delete(User $user, Order $order): bool
    {
        return false;
    }

    /**
     * Customer được tự huỷ đơn của mình trước `printed` (`Order::isCustomerCancellable()`).
     * Qua bước đó thì chỉ admin xử lý.
     */
    public function cancel(User $user, Order $order): bool
    {
        if ((int) $order->user_id !== (int) $user->id) {
            return false;
        }

        return $order->isCustomerCancellable();
    }
}
