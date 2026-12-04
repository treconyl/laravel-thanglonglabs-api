<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ProductPolicy
{
    use HandlesAuthorization;

    public function viewAny(?User $user): bool
    {
        return true; // Catalog public
    }

    public function view(?User $user, Product $product): bool
    {
        return (bool) $product->is_active || $user?->is_staff === User::IS_STAFF;
    }

    public function create(User $user): bool
    {
        return $user->is_staff === User::IS_STAFF;
    }

    public function update(User $user, Product $product): bool
    {
        return $user->is_staff === User::IS_STAFF;
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->is_staff === User::IS_STAFF;
    }

    public function import(User $user): bool
    {
        return $user->is_staff === User::IS_STAFF;
    }

    public function export(User $user): bool
    {
        return $user->is_staff === User::IS_STAFF;
    }
}
