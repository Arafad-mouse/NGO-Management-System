<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;

class CustomerPolicy extends BasePolicy
{
    // Creating a customer: staff/manager only into their own branch (Gate args: [Customer::class, branchId]).
    public function create(User $user, int $branchId): bool
    {
        return $this->sameBranch($user, $branchId);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->sameBranch($user, $customer->branch_id)
            || $this->owns($user, $customer->user_id);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $this->sameBranch($user, $customer->branch_id);
    }

    // Staff/manager may perform financial operations for a customer in their branch.
    public function interact(User $user, Customer $customer): bool
    {
        return $this->sameBranch($user, $customer->branch_id);
    }
}
