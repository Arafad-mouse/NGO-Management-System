<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuaranteeApproval extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'guarantee_id', 'decision',
        'approved_amount', 'conditions', 'notes', 'reviewed_by', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'approved_amount' => 'decimal:2',
            'decided_at' => 'datetime',
        ];
    }

    public function guarantee(): BelongsTo
    {
        return $this->belongsTo(Guarantee::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
