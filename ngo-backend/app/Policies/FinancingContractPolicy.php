<?php

namespace App\Policies;

use App\Models\FinancingContract;
use App\Models\User;

class FinancingContractPolicy extends BasePolicy
{
    public function view(User $user, FinancingContract $contract): bool
    {
        return $this->sameBranch($user, $contract->branch_id)
            || $this->owns($user, $contract->customer->user_id);
    }
}
