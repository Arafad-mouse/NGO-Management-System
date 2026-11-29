<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Guarantor extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'reference', 'full_name', 'phone',
        'alternate_phone', 'email', 'status', 'payload', 'created_by',
        'submitted_by', 'reviewed_by', 'review_notes', 'submitted_at', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(GuarantorDocument::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(GuarantorAssessment::class)->orderByDesc('version');
    }

    public function guarantees(): HasMany
    {
        return $this->hasMany(Guarantee::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(GuarantorConsent::class);
    }
}
