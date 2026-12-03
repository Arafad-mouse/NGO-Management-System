<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollateralAsset extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'customer_id', 'reference', 'category',
        'name', 'owner_name', 'estimated_value', 'assessed_value', 'currency_code',
        'attributes', 'status', 'lien_status', 'created_by', 'submitted_by', 'reviewed_by',
        'review_notes', 'submitted_at', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'estimated_value' => 'decimal:2',
            'assessed_value' => 'decimal:2',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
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
        return $this->hasMany(CollateralDocument::class);
    }

    public function valuations(): HasMany
    {
        return $this->hasMany(CollateralValuation::class)->orderByDesc('version');
    }

    public function pledges(): HasMany
    {
        return $this->hasMany(CollateralPledge::class);
    }
}
