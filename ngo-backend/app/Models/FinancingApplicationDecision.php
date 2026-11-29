<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancingApplicationDecision extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'financing_application_id', 'user_id',
        'action', 'from_status', 'to_status', 'notes', 'meta',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(FinancingApplication::class, 'financing_application_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
