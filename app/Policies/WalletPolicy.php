<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Wallet\Wallet;
use Illuminate\Auth\Access\HandlesAuthorization;

class WalletPolicy
{
    use HandlesAuthorization;

    public function before(User $user, string $ability): ?bool
    {
        if ($user->is_staff === User::IS_STAFF) {
            return true;
        }

        return null;
    }

    /**
     * Customer chỉ xem ví của chính mình.
     */
    public function view(User $user, Wallet $wallet): bool
    {
        return (int) $wallet->user_id === (int) $user->id;
    }

    /**
     * Customer không tự tạo ví (UserObserver auto-tạo khi đăng ký).
     */
    public function create(User $user): bool
    {
        return false;
    }

    /**
     * Customer không tự sửa số dư (chỉ qua deposit/withdraw flow).
     */
    public function update(User $user, Wallet $wallet): bool
    {
        return false;
    }

    public function delete(User $user, Wallet $wallet): bool
    {
        return false;
    }
}
