<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecoveryActivity extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    public const TYPES = ['call', 'visit', 'note', 'promise_to_pay'];

    public const STATUSES = ['open', 'kept', 'broken', 'closed'];

    protected $fillable = [
        'branch_id', 'loan_id', 'loan_installment_id', 'type', 'notes',
        'promised_amount', 'promised_date', 'status', 'assigned_officer_id',
        'follow_up_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'promised_amount' => 'decimal:2',
            'promised_date' => 'date',
            'follow_up_at' => 'date',
        ];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(LoanInstallment::class, 'loan_installment_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_officer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
