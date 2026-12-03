<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    public static function record(?User $actor, string $action, Model $entity, ?array $old = null, ?array $new = null): void
    {
        AuditLog::create([
            'user_id'     => $actor?->id,
            'branch_id'   => $entity->branch_id ?? $actor?->branch_id,
            'action'      => $action,
            'entity_type' => $entity::class,
            'entity_id'   => $entity->id,
            'old_values'  => $old,
            'new_values'  => $new,
            'created_at'  => Carbon::now('Asia/Dhaka'),
        ]);
    }
}
