<?php

namespace App\Policies;

use App\Models\Collection;
use App\Models\User;

class CollectionPolicy extends BasePolicy
{
    public function view(User $user, Collection $collection): bool
    {
        return $this->sameBranch($user, $collection->branch_id)
            || $this->owns($user, $collection->customer->user_id);
    }
}
