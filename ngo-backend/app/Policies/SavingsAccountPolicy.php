<?php

namespace App\Policies;

use App\Models\SavingsAccount;
use App\Models\User;

class SavingsAccountPolicy extends BasePolicy
{
    public function view(User $user, SavingsAccount $account): bool
    {
        return $this->sameBranch($user, $account->branch_id)
            || $this->owns($user, $account->customer->user_id);
    }

    // Deposit/withdraw against an account: branch staff/manager or admin.
    public function transact(User $user, SavingsAccount $account): bool
    {
        return $this->sameBranch($user, $account->branch_id);
    }
}
