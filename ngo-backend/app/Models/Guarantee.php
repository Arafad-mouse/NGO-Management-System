<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Guarantee extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'reference', 'guarantor_id',
        'customer_id', 'loan_id', 'contract_type', 'contract_id',
        'relationship', 'proposed_amount', 'approved_amount', 'currency_code',
        'start_date', 'expiry_date', 'conditions', 'status', 'proposed_by',
        'approved_by', 'activated_by', 'proposed_at', 'approved_at',
        'activated_at', 'released_at',
    ];

    protected function casts(): array
    {
        return [
            'proposed_amount' => 'decimal:2',
            'approved_amount' => 'decimal:2',
            'start_date' => 'date',
            'expiry_date' => 'date',
            'proposed_at' => 'datetime',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function guarantor(): BelongsTo
    {
        return $this->belongsTo(Guarantor::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(GuaranteeApproval::class)->orderBy('id');
    }

    public function consent(): HasOne
    {
        return $this->hasOne(GuarantorConsent::class)->where('consent_type', 'guarantee');
    }

    public function release(): HasOne
    {
        return $this->hasOne(GuaranteeRelease::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(GuaranteeDispute::class)->orderBy('id');
    }
}
