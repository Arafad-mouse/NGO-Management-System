<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Disbursement extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    public const STATUSES = [
        'pending_verification', 'authorized', 'processing',
        'completed', 'failed', 'cancelled',
    ];

    protected $fillable = [
        'branch_id', 'financing_contract_id', 'disbursement_number',
        'amount', 'currency_code', 'status', 'payment_channel',
        'payment_reference', 'failure_reason', 'idempotency_key',
        'requested_by', 'authorized_by', 'requested_at', 'authorized_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'requested_at' => 'datetime',
            'authorized_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(FinancingContract::class, 'financing_contract_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
