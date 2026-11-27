<?php

namespace App\Policies;

use App\Models\User;

abstract class BasePolicy
{
    // admin: global. manager/staff: own branch only.
    protected function sameBranch(User $user, ?int $branchId): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return in_array($user->role, ['manager', 'staff'], true)
            && $user->branch_id !== null
            && $user->branch_id === $branchId;
    }

    // customer: only records belonging to their linked customer profile.
    protected function owns(User $user, ?int $customerUserId): bool
    {
        return $user->isCustomer() && $customerUserId !== null && $customerUserId === $user->id;
    }
}
