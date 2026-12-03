<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FinancingApplication extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    public const PRODUCTS = ['murabaha', 'ijara', 'musharaka'];

    public const STATUSES = [
        'draft', 'submitted', 'under_review', 'returned_for_correction',
        'resubmitted', 'approved', 'rejected', 'cancelled',
    ];

    protected $fillable = [
        'organization_id', 'branch_id', 'customer_id', 'reference', 'product',
        'customer_type', 'requested_amount', 'currency_code',
        'product_payload', 'assessment', 'status', 'assigned_officer_id',
        'created_by', 'submitted_by', 'reviewed_by', 'decided_by',
        'submitted_at', 'reviewed_at', 'decided_at', 'decision_reason',
    ];

    protected function casts(): array
    {
        return [
            'requested_amount' => 'decimal:2',
            'product_payload' => 'array',
            'assessment' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignedOfficer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_officer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FinancingApplicationDocument::class);
    }

    public function guarantors(): HasMany
    {
        return $this->hasMany(FinancingApplicationGuarantor::class);
    }

    public function collaterals(): HasMany
    {
        return $this->hasMany(FinancingApplicationCollateral::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(FinancingApplicationDecision::class)->latest('created_at');
    }

    public function contract(): HasOne
    {
        return $this->hasOne(FinancingContract::class, 'financing_application_id');
    }
}
