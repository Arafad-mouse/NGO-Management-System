<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollateralPledge extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'collateral_asset_id', 'customer_id',
        'loan_id', 'contract_type', 'contract_id', 'financing_amount',
        'collateral_value', 'ltv_percent', 'currency_code', 'pledged_at',
        'status', 'pledged_by', 'released_by', 'released_at', 'release_reason',
        'release_evidence_path',
    ];

    protected function casts(): array
    {
        return [
            'financing_amount' => 'decimal:2',
            'collateral_value' => 'decimal:2',
            'ltv_percent' => 'decimal:2',
            'pledged_at' => 'date',
            'released_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(CollateralAsset::class, 'collateral_asset_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function pledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pledged_by');
    }

    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
