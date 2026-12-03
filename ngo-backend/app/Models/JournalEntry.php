<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JournalEntry extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'journal_id', 'journal_number', 'event', 'entry_date', 'period_id',
        'currency', 'fx_rate', 'memo', 'source_type', 'source_id', 'status',
        'posted_by', 'posted_at', 'reverses_id', 'created_by', 'branch_id',
        'submitted_by', 'submitted_at', 'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'fx_rate' => 'decimal:8',
            'posted_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class, 'journal_entry_id');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'period_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reverses_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(JournalEntry::class, 'reverses_id');
    }
}
