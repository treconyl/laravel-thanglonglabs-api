<?php

namespace App\Support;

use App\Models\User;

/** Maps the user's role to the ApexSEO connector role; null = sign-in denied. */
class ApexSeoRoleResolver
{
    public function __invoke(User $user): ?string
    {
        return match (true) {
            $user->isSuperAdmin() => 'admin',
            $user->isAdminOrSuperAdmin() => 'editor',
            default => null,
        };
    }
}
