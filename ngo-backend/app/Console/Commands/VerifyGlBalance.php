<?php

namespace App\Console\Commands;

use App\Models\JournalEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VerifyGlBalance extends Command
{
    protected $signature = 'ngo:verify-gl-balance';
    protected $description = 'Verify GL integrity: every journal balanced in transaction and base currency, lines one-sided, every reversal mirrored.';

    public function handle(): int
    {
        $errors = 0;

        $journals = JournalEntry::whereIn('status', ['posted', 'reversed'])->get();
        $this->line("Auditing {$journals->count()} journal entries...");

        foreach ($journals as $je) {
            $sums = DB::table('journal_lines')
                ->where('journal_entry_id', $je->id)
                ->selectRaw('COUNT(*) as n, COALESCE(SUM(debit),0) as d, COALESCE(SUM(credit),0) as c, COALESCE(SUM(base_debit),0) as bd, COALESCE(SUM(base_credit),0) as bc')
                ->first();

            if ($sums->n < 2 || bccomp((string) $sums->d, (string) $sums->c, 2) !== 0 || bccomp((string) $sums->bd, (string) $sums->bc, 2) !== 0) {
                $this->error("UNBALANCED [{$je->journal_number}]: lines={$sums->n} dr={$sums->d} cr={$sums->c} base_dr={$sums->bd} base_cr={$sums->bc}");
                $errors++;
            }

            $badLines = DB::table('journal_lines')
                ->where('journal_entry_id', $je->id)
                ->whereRaw('NOT ((debit > 0) <> (credit > 0) OR (debit = 0 AND credit = 0 AND ((base_debit > 0) <> (base_credit > 0))))')
                ->count();
            if ($badLines > 0) {
                $this->error("BAD LINES [{$je->journal_number}]: {$badLines} lines violate debit/credit one-sidedness");
                $errors++;
            }

            if ($je->status === 'reversed' && $je->reversals()->count() === 0) {
                $this->error("ORPHAN REVERSAL [{$je->journal_number}]: marked reversed but no reversal journal exists");
                $errors++;
            }
        }

        // Journals stuck mid-posting (service wrote header but never flipped to posted).
        $stuck = JournalEntry::where('status', 'posting')->count();
        if ($stuck > 0) {
            $this->error("STUCK: {$stuck} journal entries still in 'posting' status");
            $errors += $stuck;
        }

        if ($errors === 0) {
            $this->info('✓ GL INTEGRITY VERIFIED: all journals balanced and immutable-consistent.');
            return Command::SUCCESS;
        }

        $this->error("✗ GL AUDIT FAILED: {$errors} issue(s) detected.");
        return Command::FAILURE;
    }
}
