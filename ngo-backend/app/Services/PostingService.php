<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AccountMapping;
use App\Models\FxRate;
use App\Models\GlAccount;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Organization;
use App\Models\User;
use App\Support\OrganizationContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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

    public const EVENT_MURABAHA_ASSET_PURCHASE = 'murabaha_asset_purchase';

    public const EVENT_MURABAHA_SALE_COST = 'murabaha_sale_cost';

    public const EVENT_MURABAHA_SALE_PROFIT = 'murabaha_sale_profit';

    public const EVENT_MURABAHA_PROFIT_RECOGNITION = 'murabaha_profit_recognition';

    public const EVENT_MURABAHA_REPAYMENT = 'murabaha_repayment';

    /**
     * Post via account_mappings: resolves debit/credit accounts for
     * (event, payment_type), falling back to the '' default row.
     *
     * meta: payment_type, currency, entry_date, branch_id, memo, actor (User)
     */
    public static function postEvent(string $event, string $sourceType, int $sourceId, string $amount, array $meta = []): JournalEntry
    {
        $organizationId = self::organizationId();
        self::lockPostingKey("event:{$organizationId}:{$sourceType}:{$sourceId}:{$event}");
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

        if (! $mapping) {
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
        $organizationId = self::organizationId();
        if ((int) $je->organization_id !== $organizationId) {
            throw new InvalidArgumentException('A journal from another organization cannot be reversed.');
        }

        self::lockPostingKey("reversal:{$organizationId}:{$je->id}");
        $existing = JournalEntry::where('source_type', self::EVENT_JOURNAL_REVERSAL)
            ->where('organization_id', $organizationId)
            ->where('source_id', $je->id)
            ->where('event', self::EVENT_JOURNAL_REVERSAL)
            ->first();
        if ($existing) {
            return $existing;
        }

        $je = JournalEntry::where('organization_id', $organizationId)->lockForUpdate()->findOrFail($je->id);
        if ($je->status !== 'posted') {
            throw new InvalidArgumentException("Journal {$je->journal_number} cannot be reversed (status {$je->status}).");
        }

        $lines = $je->lines->map(fn ($l) => [
            'account_id' => $l->account_id,
            'debit' => (string) $l->credit,
            'credit' => (string) $l->debit,
        ])->all();

        $reversal = self::createJournal($lines, self::EVENT_JOURNAL_REVERSAL, self::EVENT_JOURNAL_REVERSAL, $je->id, [
            'currency' => $je->currency,
            'branch_id' => $je->branch_id,
            'memo' => 'Reversal of '.$je->journal_number.($reason ? ": {$reason}" : ''),
            'reverses_id' => $je->id,
            'journal_id' => $je->journal_id,
            'actor' => $actor,
            // FX moved since original posting: residual routes to FX Gain/Loss, not absorbed.
            'fx_residual' => true,
        ]);

        $je->status = 'reversed';
        $je->save();

        return $reversal;
    }

    private static function createJournal(array $lines, string $event, ?string $sourceType, ?int $sourceId, array $meta, bool $asDraft = false): JournalEntry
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

        // Drafts resolve their period at approval time: it may close in between.
        $period = null;
        if (! $asDraft) {
            $period = self::resolveOpenPeriod($organizationId, $entryDate);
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
        $normalized = self::normalizeLines($lines, $organizationId, $fxRate, $meta, $currency, $functional);

        $actor = $meta['actor'] ?? null;
        $journalNumber = null;
        if (! $asDraft) {
            $journalNumber = self::allocateJournalNumber($journal, $organizationId, $entryDate);
        }

        $je = JournalEntry::create([
            'organization_id' => $organizationId,
            'journal_id' => $journal->id,
            'journal_number' => $journalNumber,
            'event' => $event,
            'entry_date' => $entryDate->toDateString(),
            'period_id' => $period?->id,
            'currency' => $currency,
            'fx_rate' => $fxRate,
            'memo' => $meta['memo'] ?? null,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'status' => $asDraft ? 'draft' : 'posting',
            'posted_by' => $asDraft ? null : $actor?->id,
            'posted_at' => $asDraft ? null : Carbon::now('Asia/Dhaka'),
            'reverses_id' => $meta['reverses_id'] ?? null,
            'created_by' => $actor?->id,
            'branch_id' => $meta['branch_id'] ?? null,
        ]);

        foreach ($normalized as $n) {
            JournalLine::create($n + [
                'organization_id' => $organizationId,
                'journal_entry_id' => $je->id,
            ]);
        }

        if (! $asDraft) {
            $je->status = 'posted';
            $je->save();
            self::applyBalanceDeltas($je, $normalized, $period);
        }

        return $je;
    }

    /**
     * Create a manual journal draft. Lines carry full FX conversion from the
     * start — a draft edit recomputes them — so submission freezes everything
     * the checker approves. Number and period are allocated at approval.
     */
    public static function createDraft(array $lines, array $meta = []): JournalEntry
    {
        return self::createJournal(
            $lines,
            $meta['event'] ?? self::EVENT_MANUAL,
            $meta['source_type'] ?? null,
            $meta['source_id'] ?? null,
            $meta,
            asDraft: true,
        );
    }

    /** Replace a draft's editable content; only valid while it stays a draft. */
    public static function updateDraft(JournalEntry $je, array $lines, array $meta, User $actor): JournalEntry
    {
        $je = JournalEntry::lockForUpdate()->findOrFail($je->id);
        if ($je->status !== 'draft') {
            throw new InvalidArgumentException("Journal {$je->journal_number} is {$je->status}; only drafts can be edited.");
        }
        if ((int) $je->created_by !== (int) $actor->id) {
            throw new InvalidArgumentException('Only the maker can edit their draft.');
        }

        $organizationId = self::organizationId();
        $entryDate = isset($meta['entry_date']) ? Carbon::parse($meta['entry_date']) : Carbon::parse($je->entry_date);
        $functional = self::functionalCurrency($organizationId);
        $currency = strtoupper($meta['currency'] ?? $je->currency ?? $functional);
        $fxRate = $currency === $functional
            ? '1'
            : self::fxRate($organizationId, $currency, $functional, $entryDate);

        $meta['branch_id'] = $meta['branch_id'] ?? $je->branch_id;
        $normalized = self::normalizeLines($lines, $organizationId, $fxRate, $meta, $currency, $functional);

        $je->lines()->delete();
        foreach ($normalized as $n) {
            JournalLine::create($n + [
                'organization_id' => $organizationId,
                'journal_entry_id' => $je->id,
            ]);
        }

        $je->fill([
            'entry_date' => $entryDate->toDateString(),
            'currency' => $currency,
            'fx_rate' => $fxRate,
            'memo' => $meta['memo'] ?? $je->memo,
            'branch_id' => $meta['branch_id'] ?? $je->branch_id,
            'rejection_reason' => null,
        ]);
        $je->save();

        return $je;
    }

    /** Maker submits their draft for checking; content is frozen from this point. */
    public static function submitDraft(JournalEntry $je, User $actor): JournalEntry
    {
        $je = JournalEntry::lockForUpdate()->findOrFail($je->id);
        if ($je->status !== 'draft') {
            throw new InvalidArgumentException("Journal is {$je->status}; only drafts can be submitted.");
        }
        if ((int) $je->created_by !== (int) $actor->id) {
            throw new InvalidArgumentException('Only the maker can submit their draft.');
        }
        self::assertBalanced($je);

        $je->status = 'submitted';
        $je->submitted_by = $actor->id;
        $je->submitted_at = Carbon::now('Asia/Dhaka');
        $je->rejection_reason = null;
        $je->save();

        return $je;
    }

    /**
     * Checker approves and posts a submitted journal. The checker can never be
     * the maker, and non-admin checkers need an active designation. Number and
     * period are allocated here — the period must still be open at post time.
     */
    public static function approveAndPost(JournalEntry $je, User $actor): JournalEntry
    {
        $je = JournalEntry::lockForUpdate()->findOrFail($je->id);
        if ($je->status !== 'submitted') {
            throw new InvalidArgumentException("Journal is {$je->status}; only submitted journals can be approved.");
        }
        if ((int) $je->created_by === (int) $actor->id) {
            throw new InvalidArgumentException('Maker-checker: the checker cannot be the maker.');
        }
        self::assertCheckerAuthority($actor, (int) $je->organization_id);

        $entryDate = Carbon::parse($je->entry_date);
        $period = self::resolveOpenPeriod((int) $je->organization_id, $entryDate);
        $journal = Journal::where('organization_id', $je->organization_id)->findOrFail($je->journal_id);

        $je->journal_number = self::allocateJournalNumber($journal, (int) $je->organization_id, $entryDate);
        $je->period_id = $period->id;
        $je->status = 'posted';
        $je->posted_by = $actor->id;
        $je->posted_at = Carbon::now('Asia/Dhaka');
        $je->save();

        $lines = $je->lines()->get(['account_id', 'branch_id', 'debit', 'credit', 'currency', 'base_debit', 'base_credit'])
            ->map(fn ($line) => $line->toArray())->all();
        self::applyBalanceDeltas($je, $lines, $period);

        return $je;
    }

    /** Checker rejects a submitted journal; it returns to draft for correction. */
    public static function rejectDraft(JournalEntry $je, User $actor, string $reason): JournalEntry
    {
        $je = JournalEntry::lockForUpdate()->findOrFail($je->id);
        if ($je->status !== 'submitted') {
            throw new InvalidArgumentException("Journal is {$je->status}; only submitted journals can be rejected.");
        }
        if ((int) $je->created_by === (int) $actor->id) {
            throw new InvalidArgumentException('Maker-checker: the checker cannot be the maker.');
        }
        self::assertCheckerAuthority($actor, (int) $je->organization_id);

        $je->status = 'draft';
        $je->rejection_reason = $reason;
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

    /**
     * Validate lines and compute base amounts at the entry's FX snapshot.
     * Shared by creation and draft editing so a draft always carries the exact
     * amounts the checker will approve.
     */
    private static function normalizeLines(array $lines, int $organizationId, string $fxRate, array $meta, ?string $entryCurrency = null, ?string $functionalCurrency = null): array
    {
        if (
            isset($meta['branch_id'])
            && ! DB::table('branches')
                ->where('organization_id', $organizationId)
                ->where('id', $meta['branch_id'])
                ->exists()
        ) {
            throw new InvalidArgumentException('The selected branch does not belong to this organization.');
        }

        $totalD = '0';
        $totalC = '0';
        $normalized = [];
        foreach ($lines as $line) {
            $account = GlAccount::where('organization_id', $organizationId)
                ->findOrFail($line['account_id']);
            if (! $account->is_postable || ! $account->is_active) {
                throw new InvalidArgumentException("GL account {$account->code} is not postable.");
            }

            $d = self::round4((string) $line['debit']);
            $c = self::round4((string) $line['credit']);
            if (bccomp($d, '0', 4) > 0 === bccomp($c, '0', 4) > 0) {
                throw new InvalidArgumentException('Each journal line must have exactly one of debit or credit.');
            }
            $totalD = bcadd($totalD, $d, 4);
            $totalC = bcadd($totalC, $c, 4);

            $normalized[] = [
                'account_id' => $account->id,
                'branch_id' => $meta['branch_id'] ?? null,
                'debit' => $d,
                'credit' => $c,
                'currency' => $entryCurrency,
                'fx_rate' => $fxRate,
                'base_debit' => self::round4(bcmul($d, $fxRate, 8)),
                'base_credit' => self::round4(bcmul($c, $fxRate, 8)),
            ];
        }

        if (bccomp($totalD, $totalC, 4) !== 0 || bccomp($totalD, '0', 4) <= 0) {
            throw new InvalidArgumentException("Journal is not balanced (debits {$totalD} != credits {$totalC}).");
        }

        // Base residual: for reversals it's realized FX gain/loss (own leg);
        // otherwise it's conversion rounding — absorb it in the largest leg.
        $residual = bcsub(
            (string) array_sum(array_column($normalized, 'base_debit')),
            (string) array_sum(array_column($normalized, 'base_credit')),
            4
        );
        if (bccomp($residual, '0', 4) !== 0) {
            if (! empty($meta['fx_residual'])) {
                $gain = bccomp($residual, '0', 4) > 0;
                $normalized[] = [
                    'account_id' => GlAccount::where('organization_id', $organizationId)
                        ->where('code', $gain ? '4020' : '5010')
                        ->firstOrFail()
                        ->id,
                    'branch_id' => $meta['branch_id'] ?? null,
                    'debit' => '0',
                    'credit' => '0',
                    'currency' => $functionalCurrency,
                    'fx_rate' => '1',
                    'base_debit' => $gain ? '0' : bcmul($residual, '-1', 4),
                    'base_credit' => $gain ? $residual : '0',
                ];
            } else {
                // Rounding tolerance per converted journal, matching Sarraf's validated G2-5 rule.
                if (bccomp((string) abs((float) $residual), '0.005', 4) > 0) {
                    throw new InvalidArgumentException("Base amounts do not balance after FX conversion (residual {$residual}).");
                }
                foreach ($normalized as &$n) {
                    if (bccomp($n['base_debit'], $residual, 4) > 0) {
                        $n['base_debit'] = bcsub($n['base_debit'], $residual, 4);
                        break;
                    }
                }
                unset($n);
            }
        }

        return $normalized;
    }

    private static function resolveOpenPeriod(int $organizationId, Carbon $entryDate): AccountingPeriod
    {
        $period = AccountingPeriod::where('organization_id', $organizationId)
            ->where('status', 'open')
            ->whereDate('start_date', '<=', $entryDate)
            ->whereDate('end_date', '>=', $entryDate)
            ->orderByDesc('start_date')
            ->first();
        if (! $period) {
            throw new InvalidArgumentException("No open accounting period covers {$entryDate->toDateString()}.");
        }

        return $period;
    }

    private static function allocateJournalNumber(Journal $journal, int $organizationId, Carbon $entryDate): string
    {
        $sequenceKey = "journal_number:{$organizationId}:{$journal->id}:".$entryDate->format('Y');

        return $journal->code.'-'.$entryDate->format('Y').'-'
            .str_pad((string) SequenceService::next($sequenceKey), 6, '0', STR_PAD_LEFT);
    }

    private static function assertBalanced(JournalEntry $je): void
    {
        $sums = $je->lines()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(debit),0) as d, COALESCE(SUM(credit),0) as c')
            ->first();
        if ((int) $sums->n < 2 || bccomp((string) $sums->d, (string) $sums->c, 4) !== 0) {
            throw new InvalidArgumentException("Journal is not balanced (debits {$sums->d} != credits {$sums->c}).");
        }
    }

    /** Admins can always check; anyone else needs an active checker designation. */
    private static function assertCheckerAuthority(User $user, int $organizationId): void
    {
        if ($user->role === 'admin') {
            return;
        }
        $now = Carbon::now();
        $designated = DB::table('gl_checker_designations')
            ->where('organization_id', $organizationId)
            ->where('user_id', $user->id)
            ->where('active', true)
            ->where('effective_from', '<=', $now)
            ->where(function ($query) use ($now) {
                $query->whereNull('effective_to')->orWhere('effective_to', '>', $now);
            })
            ->exists();
        if (! $designated) {
            throw new InvalidArgumentException('User is not a designated journal checker.');
        }
    }

    /**
     * Update balance projections inside the posting transaction — the journal,
     * its lines and the balance deltas commit or roll back together. New rows
     * lazily carry forward the closing balance of the same key's latest prior
     * period; opening is fixed at insert, increments keep closing = opening +
     * period movement true by construction.
     */
    private static function applyBalanceDeltas(JournalEntry $je, array $lines, AccountingPeriod $period): void
    {
        foreach ($lines as $line) {
            $opening = self::carryForwardOpening($je, $period, $line);
            $params = [
                'org' => $je->organization_id,
                'account' => $line['account_id'],
                'period' => $period->id,
                'branch' => $line['branch_id'],
                'currency' => $line['currency'] ?? $je->currency,
                'od' => $opening[0],
                'oc' => $opening[1],
                'd' => $line['debit'],
                'c' => $line['credit'],
                'bd' => $line['base_debit'],
                'bc' => $line['base_credit'],
            ];

            if (DB::getDriverName() === 'pgsql') {
                DB::statement(<<<'SQL'
                    INSERT INTO gl_account_balances
                        (organization_id, account_id, period_id, branch_id, currency,
                         opening_base_debit, opening_base_credit, period_debit, period_credit,
                         period_base_debit, period_base_credit, closing_base_debit, closing_base_credit,
                         created_at, updated_at)
                    VALUES (:org, :account, :period, :branch, :currency,
                         :od, :oc, :d, :c, :bd, :bc,
                         CAST(:od2 AS numeric) + CAST(:bd2 AS numeric), CAST(:oc2 AS numeric) + CAST(:bc2 AS numeric), now(), now())
                    ON CONFLICT (organization_id, account_id, period_id, branch_id, currency)
                    DO UPDATE SET
                        period_debit = gl_account_balances.period_debit + EXCLUDED.period_debit,
                        period_credit = gl_account_balances.period_credit + EXCLUDED.period_credit,
                        period_base_debit = gl_account_balances.period_base_debit + EXCLUDED.period_base_debit,
                        period_base_credit = gl_account_balances.period_base_credit + EXCLUDED.period_base_credit,
                        closing_base_debit = gl_account_balances.closing_base_debit + EXCLUDED.period_base_debit,
                        closing_base_credit = gl_account_balances.closing_base_credit + EXCLUDED.period_base_credit,
                        updated_at = now()
                SQL, [
                    'org' => $params['org'], 'account' => $params['account'], 'period' => $params['period'],
                    'branch' => $params['branch'], 'currency' => $params['currency'],
                    'od' => $params['od'], 'oc' => $params['oc'],
                    'd' => $params['d'], 'c' => $params['c'], 'bd' => $params['bd'], 'bc' => $params['bc'],
                    'od2' => $params['od'], 'oc2' => $params['oc'], 'bd2' => $params['bd'], 'bc2' => $params['bc'],
                ]);
            } else {
                // sqlite has no NULLS NOT DISTINCT conflict inference — single-threaded
                // test driver, select-then-write is sufficient there.
                $existing = DB::table('gl_account_balances')
                    ->where('organization_id', $params['org'])
                    ->where('account_id', $params['account'])
                    ->where('period_id', $params['period'])
                    ->where('currency', $params['currency'])
                    ->where(fn ($q) => $params['branch'] === null ? $q->whereNull('branch_id') : $q->where('branch_id', $params['branch']))
                    ->first();
                if ($existing) {
                    DB::table('gl_account_balances')->where('id', $existing->id)->update([
                        'period_debit' => bcadd((string) $existing->period_debit, (string) $params['d'], 4),
                        'period_credit' => bcadd((string) $existing->period_credit, (string) $params['c'], 4),
                        'period_base_debit' => bcadd((string) $existing->period_base_debit, (string) $params['bd'], 4),
                        'period_base_credit' => bcadd((string) $existing->period_base_credit, (string) $params['bc'], 4),
                        'closing_base_debit' => bcadd((string) $existing->closing_base_debit, (string) $params['bd'], 4),
                        'closing_base_credit' => bcadd((string) $existing->closing_base_credit, (string) $params['bc'], 4),
                        'updated_at' => Carbon::now(),
                    ]);
                } else {
                    DB::table('gl_account_balances')->insert([
                        'organization_id' => $params['org'],
                        'account_id' => $params['account'],
                        'period_id' => $params['period'],
                        'branch_id' => $params['branch'],
                        'currency' => $params['currency'],
                        'opening_base_debit' => $params['od'],
                        'opening_base_credit' => $params['oc'],
                        'period_debit' => $params['d'],
                        'period_credit' => $params['c'],
                        'period_base_debit' => $params['bd'],
                        'period_base_credit' => $params['bc'],
                        'closing_base_debit' => bcadd((string) $params['od'], (string) $params['bd'], 4),
                        'closing_base_credit' => bcadd((string) $params['oc'], (string) $params['bc'], 4),
                        'created_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);
                }
            }
        }
    }

    /** Closing base balance of the same key's latest prior period, or zero. @return array{string, string} */
    private static function carryForwardOpening(JournalEntry $je, AccountingPeriod $period, array $line): array
    {
        $prior = DB::table('gl_account_balances as gab')
            ->join('accounting_periods as ap', 'ap.id', '=', 'gab.period_id')
            ->where('gab.organization_id', $je->organization_id)
            ->where('gab.account_id', $line['account_id'])
            ->where('gab.currency', $line['currency'] ?? $je->currency)
            ->where(function ($q) use ($line) {
                $line['branch_id'] === null ? $q->whereNull('gab.branch_id') : $q->where('gab.branch_id', $line['branch_id']);
            })
            ->where('ap.start_date', '<', $period->start_date)
            ->orderByDesc('ap.start_date')
            ->first(['gab.closing_base_debit', 'gab.closing_base_credit']);

        return $prior
            ? [(string) $prior->closing_base_debit, (string) $prior->closing_base_credit]
            : ['0', '0'];
    }

    /** Round half-up to 4dp — the ledger's monetary precision (matches Sarraf's per-line rule). */
    private static function round4(string $value): string
    {
        if (! is_numeric($value)) {
            throw new InvalidArgumentException("Amount '{$value}' is not numeric.");
        }
        $negative = bccomp($value, '0', 8) < 0;
        $absolute = $negative ? bcmul($value, '-1', 8) : $value;
        $rounded = bcdiv(bcadd(bcmul($absolute, '10000', 8), '0.5', 8), '1', 0);
        $result = bcdiv($rounded, '10000', 4);

        return $negative ? bcmul($result, '-1', 4) : $result;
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

    private static function lockPostingKey(string $key): void
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
        }
    }
}
