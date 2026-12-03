<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MurabahaProcurement extends Model
{
    use BelongsToOrganization;

    public const STATUSES = ['pending', 'purchased', 'ownership_verified', 'sold'];

    protected $fillable = [
        'organization_id', 'branch_id', 'financing_contract_id',
        'supplier_name', 'supplier_contact', 'supplier_invoice_ref', 'quotation_ref',
        'asset_description', 'purchase_cost',
        'purchased_at', 'purchase_recorded_by',
        'supplier_settled_at', 'supplier_settlement_reference', 'supplier_settlement_amount', 'supplier_settled_by',
        'ownership_evidence', 'possession_evidence',
        'ownership_verified_at', 'ownership_verified_by',
        'possession_verified_at', 'possession_verified_by',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'purchase_cost' => 'decimal:4',
            'supplier_settlement_amount' => 'decimal:4',
            'ownership_evidence' => 'array',
            'possession_evidence' => 'array',
            'purchased_at' => 'datetime',
            'supplier_settled_at' => 'datetime',
            'ownership_verified_at' => 'datetime',
            'possession_verified_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(FinancingContract::class, 'financing_contract_id');
    }
}
