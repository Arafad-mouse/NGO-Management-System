<?php

namespace App\Console\Commands;

use App\Models\Loan;
use App\Models\LoanInstallment;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MarkLoansOverdue extends Command
{
    protected $signature = 'loans:mark-overdue {--date= : Reference date (Y-m-d), defaults to today}';

    protected $description = 'Mark past-due installments and loans as overdue.';

    public function handle(): int
    {
        $date = Carbon::parse($this->option('date') ?? Carbon::now('Asia/Dhaka')->format('Y-m-d'))->startOfDay();

        $installments = DB::transaction(function () use ($date): int {
            $count = LoanInstallment::whereIn('status', ['pending', 'partial'])
                ->where('due_date', '<', $date->format('Y-m-d'))
                ->update(['status' => 'overdue']);

            Loan::where('status', 'active')
                ->whereHas('installments', fn ($q) => $q->where('status', 'overdue'))
                ->update(['status' => 'overdue']);

            return $count;
        });

        $this->info("Marked {$installments} installments overdue.");

        return self::SUCCESS;
    }
}
