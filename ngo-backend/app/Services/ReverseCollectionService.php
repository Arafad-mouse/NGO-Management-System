<?php

namespace App\Services;

use App\Models\Collection;
use App\Models\JournalEntry;
use App\Models\LoanInstallment;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reverses a completed collection atomically: mirrored journals, restored
 * installment/loan/savings derived state. Never deletes history.
 */
class ReverseCollectionService
{
    public static function execute(int $collectionId, User $approver, ?string $reason = null): Collection
    {
        return DB::transaction(function () use ($collectionId, $approver, $reason) {
            $collection = Collection::where('id', $collectionId)->lockForUpdate()->firstOrFail();

            if ($collection->status !== 'completed') {
                throw new InvalidArgumentException("Collection {$collection->receipt_number} is not completed (status {$collection->status}).");
            }

            // Savings clawback feasibility first — reversal is atomic.
            foreach ($collection->allocations->where('type', 'savings') as $alloc) {
                $acc = SavingsAccount::where('id', $alloc->savings_account_id)->lockForUpdate()->firstOrFail();
                if (bccomp((string) $alloc->amount, (string) $acc->cached_balance, 2) > 0) {
                    throw new InvalidArgumentException(
                        "Cannot reverse: savings deposit of {$alloc->amount} on receipt {$collection->receipt_number} has already been withdrawn (balance {$acc->cached_balance})."
                    );
                }
            }

            // Flip status first so derived allocation sums (completed-only) exclude it.
            $collection->status = 'reversed';
            $collection->save();

            // Mirror every journal this collection posted.
            $journals = JournalEntry::where('source_type', Collection::class)
                ->where('source_id', $collection->id)
                ->where('status', 'posted')
                ->lockForUpdate()
                ->get();
            foreach ($journals as $je) {
                PostingService::reverse($je, $approver, "Reversal of receipt {$collection->receipt_number}");
            }

            // Restore loan side.
            foreach ($collection->allocations->where('type', 'loan') as $alloc) {
                $loan = $alloc->loan()->lockForUpdate()->first();
                if ($loan) {
                    $loan->cached_outstanding = bcadd((string) $loan->cached_outstanding, (string) $alloc->amount, 2);
                    $loan->cached_total_paid = bcsub((string) $loan->cached_total_paid, (string) $alloc->amount, 2);
                    // completed loans reopen; prior overdue state is not recoverable
                    if ($loan->status === 'completed') {
                        $loan->status = 'active';
                    }
                    // Re-derive recognized charge from restored paid amount (exact, no residue).
                    if (bccomp((string) $loan->total_payable_amount, '0', 2) > 0) {
                        $ratio = bcdiv((string) $loan->cached_total_paid, (string) $loan->total_payable_amount, 6);
                        $loan->cached_charge_recognized = bcmul((string) $loan->service_charge_amount, $ratio, 2);
                    }
                    $loan->save();
                }

                $inst = $alloc->loan_installment_id
                    ? LoanInstallment::where('id', $alloc->loan_installment_id)->lockForUpdate()->first()
                    : null;
                if ($inst) {
                    $paid = LoanBalanceService::getInstallmentPaid($inst);
                    if (bccomp($paid, '0.00', 2) <= 0) {
                        $inst->status = 'pending';
                        $inst->paid_at = null;
                    } elseif (bccomp($paid, (string) $inst->expected_amount, 2) < 0) {
                        $inst->status = 'partial';
                        $inst->paid_at = null;
                    }
                    $inst->save();
                }
            }

            // Restore savings side.
            foreach ($collection->allocations->where('type', 'savings') as $alloc) {
                $acc = SavingsAccount::where('id', $alloc->savings_account_id)->lockForUpdate()->firstOrFail();
                $balanceBefore = (string) $acc->cached_balance;
                $balanceAfter = bcsub($balanceBefore, (string) $alloc->amount, 2);

                SavingsTransaction::create([
                    'savings_account_id' => $acc->id,
                    'type'               => 'adjustment',
                    'amount'             => $alloc->amount,
                    'balance_before'     => $balanceBefore,
                    'balance_after'      => $balanceAfter,
                    'reference_type'     => 'collection_reversal',
                    'reference_id'       => $collection->id,
                    'transaction_date'   => Carbon::now('Asia/Dhaka')->format('Y-m-d'),
                    'note'               => "Reversal of receipt {$collection->receipt_number}" . ($reason ? ": {$reason}" : ''),
                    'created_by'         => $approver->id,
                ]);

                $acc->cached_balance = $balanceAfter;
                $acc->save();
            }

            AuditLogger::record($approver, 'collection.reversed', $collection,
                ['status' => 'completed'],
                ['status' => 'reversed', 'reason' => $reason]);

            return $collection;
        });
    }
}
