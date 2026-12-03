<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FinancingContract extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    public const STATUSES = [
        'pending_disbursement', 'active', 'completed', 'closed', 'cancelled',
    ];

    protected $fillable = [
        'branch_id', 'customer_id', 'financing_application_id', 'loan_id',
        'reference', 'product', 'status', 'contract_terms',
        'principal_amount', 'profit_amount', 'total_payable_amount',
        'currency_code', 'start_date', 'end_date', 'approved_by', 'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'contract_terms' => 'array',
            'principal_amount' => 'decimal:2',
            'profit_amount' => 'decimal:2',
            'total_payable_amount' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
            'activated_at' => 'datetime',
        ];
    }

    public function murabahaProcurement(): HasOne
    {
        return $this->hasOne(MurabahaProcurement::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(FinancingApplication::class, 'financing_application_id');
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function disbursement(): HasOne
    {
        return $this->hasOne(Disbursement::class);
    }
}
