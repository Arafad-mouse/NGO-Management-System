<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AccountMapping;
use App\Models\Currency;
use App\Models\FxRate;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Organization;
use App\Models\Journal;
use App\Models\User;
use App\Support\OrganizationContext;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Single gateway for all ledger writes. Every financial event posts exactly one
 * balanced journal per (source_type, source_id, event) — idempotent by unique key.
 * MUST be called inside the caller's DB::transaction.
 */
class PostingService
{
    public const EVENT_LOAN_DISBURSEMENT = 'loan_disbursement';
    public const EVENT_SERVICE_CHARGE_AT_DISBURSEMENT = 'service_charge_at_disbursement';
    public const EVENT_LOAN_REPAYMENT = 'loan_repayment';
    public const EVENT_SAVINGS_DEPOSIT = 'savings_deposit';
    public const EVENT_SAVINGS_WITHDRAWAL = 'savings_withdrawal';
    public const EVENT_SERVICE_CHARGE_RECOGNITION = 'service_charge_recognition';
    public const EVENT_JOURNAL_REVERSAL = 'journal_reversal';
    public const EVENT_OPENING_BALANCE = 'opening_balance';
    public const EVENT_MANUAL = 'manual';

    /**
     * Post via account_mappings: resolves debit/credit accounts for
     * (event, payment_type), falling back to the '' default row.
     *
     * meta: payment_type, currency, entry_date, branch_id, memo, actor (User)
     */
    public static function postEvent(string $event, string $sourceType, int $sourceId, string $amount, array $meta = []): JournalEntry
    {
        $organizationId = self::organizationId();
        $existing = JournalEntry::where('source_type', $sourceType)
            ->where('organization_id', $organizationId)
            ->where('source_id', $sourceId)
            ->where('event', $event)
            ->first();
        if ($existing) {
            return $existing;
        }

        $paymentType = (string) ($meta['payment_type'] ?? '');
        $mapping = AccountMapping::where('organization_id', $organizationId)
            ->where('event', $event)
            ->whereIn('payment_type', [$paymentType, ''])
            ->orderByRaw('CASE WHEN payment_type = ? THEN 0 ELSE 1 END', [$paymentType])
            ->first();

        if (!$mapping) {
            throw new InvalidArgumentException("No GL account mapping for event '{$event}' payment_type '{$paymentType}'.");
        }

        return self::createJournal([
            ['account_id' => $mapping->debit_account_id,  'debit' => $amount, 'credit' => '0'],
            ['account_id' => $mapping->credit_account_id, 'debit' => '0',     'credit' => $amount],
        ], $event, $sourceType, $sourceId, array_replace($meta, ['journal_id' => $mapping->journal_id]));
    }

    /**
     * Post an explicit journal (lines: [{account_id, debit, credit}, ...]).
     * meta: event, currency, entry_date, branch_id, memo, actor, reverses_id
     */
    public static function postManual(array $lines, array $meta = []): JournalEntry
    {
        return self::createJournal(
            $lines,
            $meta['event'] ?? self::EVENT_MANUAL,
            $meta['source_type'] ?? null,
            $meta['source_id'] ?? null,
            $meta,
        );
    }

    /**
     * Reverse a posted journal: mirrored legs at today's FX snapshot; any FX move
     * posts the residual base difference to FX Gain/Loss. Once-only per journal.
     */
    public static function reverse(JournalEntry $je, ?User $actor, ?string $reason = null): JournalEntry
    {
        if ($je->status !== 'posted') {
            throw new InvalidArgumentException("Journal {$je->journal_number} cannot be reversed (status {$je->status}).");
        }

        $existing = JournalEntry::where('source_type', self::EVENT_JOURNAL_REVERSAL)
            ->where('organization_id', self::organizationId())
            ->where('source_id', $je->id)
            ->where('event', self::EVENT_JOURNAL_REVERSAL)
            ->first();
        if ($existing) {
            return $existing;
        }

        $lines = $je->lines->map(fn($l) => [
            'account_id' => $l->account_id,
            'debit'      => (string) $l->credit,
            'credit'     => (string) $l->debit,
        ])->all();

        $reversal = self::createJournal($lines, self::EVENT_JOURNAL_REVERSAL, self::EVENT_JOURNAL_REVERSAL, $je->id, [
            'currency'    => $je->currency,
            'branch_id'   => $je->branch_id,
            'memo'        => 'Reversal of ' . $je->journal_number . ($reason ? ": {$reason}" : ''),
            'reverses_id' => $je->id,
            'journal_id'  => $je->journal_id,
            'actor'       => $actor,
            // FX moved since original posting: residual routes to FX Gain/Loss, not absorbed.
            'fx_residual' => true,
        ]);

        $je->status = 'reversed';
        $je->save();

        return $reversal;
    }

    private static function createJournal(array $lines, string $event, ?string $sourceType, ?int $sourceId, array $meta): JournalEntry
    {
        $organizationId = self::organizationId();
        $organization = Organization::query()->findOrFail($organizationId);
        if ($organization->accounting_status !== 'ready' || $organization->status !== 'active') {
            throw new InvalidArgumentException('Accounting is not ready for this organization.');
        }

        $entryDate = isset($meta['entry_date']) ? Carbon::parse($meta['entry_date']) : Carbon::now('Asia/Dhaka');
        $functional = self::functionalCurrency($organizationId);
        $currency = strtoupper($meta['currency'] ?? $functional);
        $fxRate = $currency === $functional
            ? '1'
            : self::fxRate($organizationId, $currency, $functional, $entryDate);

        $period = AccountingPeriod::where('organization_id', $organizationId)
            ->where('status', 'open')
            ->whereDate('start_date', '<=', $entryDate)
            ->whereDate('end_date', '>=', $entryDate)
            ->orderByDesc('start_date')
            ->first();
        if (!$period) {
            throw new InvalidArgumentException("No open accounting period covers {$entryDate->toDateString()}.");
        }

        $journal = Journal::where('organization_id', $organizationId)
            ->whereKey($meta['journal_id'] ?? null)
            ->where('is_active', true)
            ->first();
        if (! $journal && empty($meta['journal_id'])) {
            $journal = Journal::where('organization_id', $organizationId)
                ->where('code', 'JV')
                ->where('is_active', true)
                ->first();
        }
        if (! $journal) {
            throw new InvalidArgumentException('No active journal is configured for this accounting event.');
        }

        $totalD = '0';
        $totalC = '0';
        $normalized = [];
        foreach ($lines as $line) {
            $account = GlAccount::where('organization_id', $organizationId)
                ->findOrFail($line['account_id']);
            if (!$account->is_postable || !$account->is_active) {
                throw new InvalidArgumentException("GL account {$account->code} is not postable.");
            }

            $d = number_format((float) $line['debit'], 2, '.', '');
            $c = number_format((float) $line['credit'], 2, '.', '');
            if (bccomp($d, '0', 2) > 0 === bccomp($c, '0', 2) > 0) {
                throw new InvalidArgumentException('Each journal line must have exactly one of debit or credit.');
            }
            $totalD = bcadd($totalD, $d, 2);
            $totalC = bcadd($totalC, $c, 2);

            $normalized[] = [
                'account_id'  => $account->id,
                'branch_id'   => $meta['branch_id'] ?? null,
                'debit'       => $d,
                'credit'      => $c,
                'base_debit'  => bcmul($d, $fxRate, 2),
                'base_credit' => bcmul($c, $fxRate, 2),
            ];
        }

        if (bccomp($totalD, $totalC, 2) !== 0 || bccomp($totalD, '0', 2) <= 0) {
            throw new InvalidArgumentException("Journal is not balanced (debits {$totalD} != credits {$totalC}).");
        }

        // Base residual: for reversals it's realized FX gain/loss (own leg);
        // otherwise it's conversion rounding — absorb it in the largest leg.
        $residual = bcsub(
            (string) array_sum(array_column($normalized, 'base_debit')),
            (string) array_sum(array_column($normalized, 'base_credit')),
            2
        );
        if (bccomp($residual, '0', 2) !== 0) {
            if (!empty($meta['fx_residual'])) {
                $gain = bccomp($residual, '0', 2) > 0;
                $normalized[] = [
                    'account_id'  => GlAccount::where('organization_id', $organizationId)
                        ->where('code', $gain ? '4020' : '5010')
                        ->firstOrFail()
                        ->id,
                    'branch_id'   => $meta['branch_id'] ?? null,
                    'debit'       => '0',
                    'credit'      => '0',
                    'base_debit'  => $gain ? '0' : bcmul($residual, '-1', 2),
                    'base_credit' => $gain ? $residual : '0',
                ];
            } else {
                if (abs((float) $residual) > 0.05) {
                    throw new InvalidArgumentException("Base amounts do not balance after FX conversion (residual {$residual}).");
                }
                foreach ($normalized as &$n) {
                    if (bccomp($n['base_debit'], $residual, 2) > 0) {
                        $n['base_debit'] = bcsub($n['base_debit'], $residual, 2);
                        break;
                    }
                }
                unset($n);
            }
        }

        $actor = $meta['actor'] ?? null;
        $sequenceKey = "journal_number:{$organizationId}:{$journal->id}:".$entryDate->format('Y');
        $journalNumber = $journal->code.'-'.$entryDate->format('Y').'-'
            .str_pad((string) SequenceService::next($sequenceKey), 6, '0', STR_PAD_LEFT);

        $je = JournalEntry::create([
            'organization_id' => $organizationId,
            'journal_id'      => $journal->id,
            'journal_number' => $journalNumber,
            'event'          => $event,
            'entry_date'     => $entryDate->toDateString(),
            'period_id'      => $period->id,
            'currency'       => $currency,
            'fx_rate'        => $fxRate,
            'memo'           => $meta['memo'] ?? null,
            'source_type'    => $sourceType,
            'source_id'      => $sourceId,
            'status'         => 'posting',
            'posted_by'      => $actor?->id,
            'posted_at'      => Carbon::now('Asia/Dhaka'),
            'reverses_id'    => $meta['reverses_id'] ?? null,
            'created_by'     => $actor?->id,
            'branch_id'      => $meta['branch_id'] ?? null,
        ]);

        foreach ($normalized as $n) {
            JournalLine::create($n + [
                'organization_id' => $organizationId,
                'journal_entry_id' => $je->id,
            ]);
        }

        $je->status = 'posted';
        $je->save();

        return $je;
    }

    public static function functionalCurrency(?int $organizationId = null): string
    {
        $organizationId ??= self::organizationId();

        return Organization::query()->whereKey($organizationId)->value('primary_currency') ?? 'SLSH';
    }

    private static function fxRate(int $organizationId, string $from, string $to, Carbon $date): string
    {
        $rate = FxRate::where('organization_id', $organizationId)
            ->where('from_ccy', $from)
            ->where('to_ccy', $to)
            ->whereDate('rate_date', '<=', $date)
            ->orderByDesc('rate_date')
            ->orderByDesc('id')
            ->value('rate');

        if ($rate === null) {
            throw new InvalidArgumentException("No FX rate {$from}->{$to} on or before {$date->toDateString()}.");
        }

        return (string) $rate;
    }

    private static function organizationId(): int
    {
        $organizationId = app(OrganizationContext::class)->id();
        if ($organizationId === null && app()->environment('testing')) {
            $organizationId = Organization::query()->where('is_legacy', true)->value('id');
        }

        if ($organizationId === null) {
            throw new InvalidArgumentException('An active organization context is required for financial posting.');
        }

        return $organizationId;
    }
}
