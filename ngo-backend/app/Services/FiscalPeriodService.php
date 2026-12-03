<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\ReversalRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Fiscal period lifecycle. Only open periods accept postings (enforced in
 * PostingService). Closing requires a clean readiness check; reopening is an
 * authorized, audited admin action; locked is terminal.
 */
class FiscalPeriodService
{
    /**
     * Everything blocking a period close. Draft and submitted journals inside
     * the period are un-reviewed financial content; pending reversal requests
     * targeting the period's journals are unfinished financial business.
     *
     * @return array<int, array{blocker: string, detail: string}>
     */
    public static function closeReadiness(AccountingPeriod $period): array
    {
        $blockers = [];

        // Drafts have no period_id yet (allocated at approval) — match by entry_date.
        $openJournals = JournalEntry::whereIn('status', ['draft', 'submitted'])
            ->whereDate('entry_date', '>=', $period->start_date)
            ->whereDate('entry_date', '<=', $period->end_date)
            ->count();
        if ($openJournals > 0) {
            $blockers[] = [
                'blocker' => 'unposted_journals',
                'detail' => "{$openJournals} draft/submitted journal(s) in this period",
            ];
        }

        $pendingReversals = ReversalRequest::where('status', 'pending')
            ->where('target_type', 'journal_entry')
            ->whereIn('target_id', JournalEntry::where('period_id', $period->id)->select('id'))
            ->count();
        if ($pendingReversals > 0) {
            $blockers[] = [
                'blocker' => 'pending_reversals',
                'detail' => "{$pendingReversals} pending reversal request(s) on this period's journals",
            ];
        }

        return $blockers;
    }

    public static function close(AccountingPeriod $period, User $actor): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $actor) {
            $locked = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($locked->status !== 'open') {
                throw new InvalidArgumentException("Period is {$locked->status}; only open periods can be closed.");
            }
            $blockers = self::closeReadiness($locked);
            if ($blockers !== []) {
                throw new InvalidArgumentException('Period close blocked: '.implode('; ', array_column($blockers, 'detail')));
            }

            $locked->status = 'closed';
            $locked->closed_at = Carbon::now('Asia/Dhaka');
            $locked->save();

            AuditLogger::record($actor, 'gl.period.closed', $locked, ['status' => 'open'], ['status' => 'closed']);

            return $locked;
        });
    }

    /** Reopening is the exceptional path — always audited, never from locked. */
    public static function reopen(AccountingPeriod $period, User $actor, string $reason): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $actor, $reason) {
            $locked = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($locked->status === 'locked') {
                throw new InvalidArgumentException('Locked periods cannot be reopened.');
            }
            if ($locked->status !== 'closed') {
                throw new InvalidArgumentException("Period is {$locked->status}; only closed periods can be reopened.");
            }

            $locked->status = 'open';
            $locked->closed_at = null;
            $locked->save();

            AuditLogger::record($actor, 'gl.period.reopened', $locked, ['status' => 'closed'], [
                'status' => 'open',
                'reason' => $reason,
            ]);

            return $locked;
        });
    }

    /** Locking is terminal: the period can never accept postings or reopen again. */
    public static function lock(AccountingPeriod $period, User $actor): AccountingPeriod
    {
        return DB::transaction(function () use ($period, $actor) {
            $locked = AccountingPeriod::lockForUpdate()->findOrFail($period->id);
            if ($locked->status !== 'closed') {
                throw new InvalidArgumentException("Period is {$locked->status}; only closed periods can be locked.");
            }

            $locked->status = 'locked';
            $locked->save();

            AuditLogger::record($actor, 'gl.period.locked', $locked, ['status' => 'closed'], ['status' => 'locked']);

            return $locked;
        });
    }
}
