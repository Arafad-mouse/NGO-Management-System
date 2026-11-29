<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuarantorConsent extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'guarantor_id', 'guarantee_id',
        'consent_type', 'terms_version', 'method', 'consented_name',
        'coverage_amount', 'currency_code', 'contract_type', 'contract_id',
        'conditions_snapshot', 'evidence_path', 'captured_by', 'consented_at',
    ];

    protected function casts(): array
    {
        return [
            'conditions_snapshot' => 'encrypted:array',
            'coverage_amount' => 'decimal:2',
            'consented_at' => 'datetime',
        ];
    }

    public function guarantor(): BelongsTo
    {
        return $this->belongsTo(Guarantor::class);
    }

    public function guarantee(): BelongsTo
    {
        return $this->belongsTo(Guarantee::class);
    }
}
