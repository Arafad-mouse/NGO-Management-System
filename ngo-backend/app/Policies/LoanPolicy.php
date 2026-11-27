<?php

namespace App\Policies;

use App\Models\Loan;
use App\Models\User;

class LoanPolicy extends BasePolicy
{
    public function view(User $user, Loan $loan): bool
    {
        return $this->sameBranch($user, $loan->branch_id)
            || $this->owns($user, $loan->customer->user_id);
    }
}
