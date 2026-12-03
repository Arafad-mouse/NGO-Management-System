<?php

namespace App\Policies;

use App\Models\Disbursement;
use App\Models\User;

class DisbursementPolicy extends BasePolicy
{
    public function view(User $user, Disbursement $disbursement): bool
    {
        return $this->sameBranch($user, $disbursement->branch_id);
    }

    public function authorize(User $user, Disbursement $disbursement): bool
    {
        return $this->sameBranch($user, $disbursement->branch_id)
            && in_array($user->role, ['admin', 'manager'], true);
    }

    public function execute(User $user, Disbursement $disbursement): bool
    {
        return $this->authorize($user, $disbursement);
    }

    public function fail(User $user, Disbursement $disbursement): bool
    {
        return $this->authorize($user, $disbursement);
    }

    public function cancel(User $user, Disbursement $disbursement): bool
    {
        return $this->sameBranch($user, $disbursement->branch_id)
            && in_array($user->role, ['admin', 'manager'], true);
    }
}
