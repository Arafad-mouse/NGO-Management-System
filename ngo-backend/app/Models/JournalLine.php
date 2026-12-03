<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JournalLine extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'journal_entry_id', 'account_id', 'branch_id',
        'debit', 'credit', 'currency', 'fx_rate', 'base_debit', 'base_credit',
    ];

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
            'fx_rate' => 'decimal:8',
            'base_debit' => 'decimal:4',
            'base_credit' => 'decimal:4',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'account_id');
    }
}
