<?php

namespace App\Services;

use App\Models\FinancingContract;
use App\Models\Loan;
use App\Models\MurabahaProcurement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Genuine Murabaha lifecycle: the institution purchases the asset, ownership
 * and possession are evidenced and verified, and only then may the institution
 * sell to the customer at the agreed fixed price. The sale creates the
 * receivable — never a cash transfer to the customer.
 */
class MurabahaLifecycleService
{
    /**
     * Ownership/possession verification is the Sharia gate: no verification,
     * no sale. The verifier must not be the officer who recorded the purchase.
     */
    public function verifyOwnership(MurabahaProcurement $procurement, User $verifier): MurabahaProcurement
    {
        $procurement = MurabahaProcurement::whereKey($procurement->id)->lockForUpdate()->firstOrFail();

        if ($procurement->status !== 'purchased') {
            throw new InvalidArgumentException("Ownership can only be verified after the purchase is settled (status {$procurement->status}).");
        }
        if ((int) $procurement->purchase_recorded_by === (int) $verifier->id) {
            throw new InvalidArgumentException('The officer who recorded the purchase cannot verify ownership.');
        }
        if (empty($procurement->ownership_evidence)) {
            throw new InvalidArgumentException('Ownership evidence must be uploaded before verification.');
        }
        if (empty($procurement->possession_evidence)) {
            throw new InvalidArgumentException('Possession or delivery evidence must be uploaded before verification.');
        }

        $procurement->update([
            'ownership_verified_at' => now(),
            'ownership_verified_by' => $verifier->id,
            'possession_verified_at' => now(),
            'possession_verified_by' => $verifier->id,
            'status' => 'ownership_verified',
        ]);
        $procurement->contract->update(['status' => 'ownership_verified']);
        AuditLogger::record($verifier, 'murabaha.ownership_verified', $procurement, null, ['status' => 'ownership_verified']);

        return $procurement;
    }

    /**
     * Execute the Murabaha sale: freeze the agreed price into a receivable,
     * generate the exact instalment schedule, post the sale accounting events.
     * Blocked unless ownership is verified, security is satisfied, and the
     * contract has not already been sold.
     */
    public function executeSale(FinancingContract $contract, User $actor): FinancingContract
    {
        return DB::transaction(function () use ($contract, $actor) {
            $contract = FinancingContract::whereKey($contract->id)->lockForUpdate()->firstOrFail();
            $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->lockForUpdate()->first();

            if ($procurement === null) {
                throw new InvalidArgumentException("Contract {$contract->reference} has no procurement record.");
            }
            if ($contract->status !== 'ownership_verified' || $procurement->status !== 'ownership_verified') {
                throw new InvalidArgumentException(
                    "The Murabaha sale cannot execute before institution ownership and possession are verified (contract {$contract->status})."
                );
            }
            if ($contract->loan_id !== null) {
                throw new InvalidArgumentException("Contract {$contract->reference} has already been sold.");
            }

            $application = $contract->application;
            $security = ReleaseSecurityGate::assertSatisfied($application, $contract);

            $loan = $this->createReceivable($contract, $procurement, $application, $actor);
            $procurement->update(['status' => 'sold']);
            $contract->update(['status' => 'active', 'loan_id' => $loan->id, 'activated_at' => now()]);

            AuditLogger::record($actor, 'murabaha.sale_executed', $contract, null, [
                'status' => 'active', 'loan_id' => $loan->id, 'security' => $security,
            ]);

            return $contract->fresh('loan');
        });
    }

    /**
     * The receivable: cost and profit stay separate on the ledger, the selling
     * price is whatever was frozen on the contract — product configuration
     * changes afterwards cannot rewrite it.
     */
    private function createReceivable(FinancingContract $contract, MurabahaProcurement $procurement, $application, User $actor): Loan
    {
        $terms = $contract->contract_terms ?? [];
        $count = (int) ($terms['number_of_installments'] ?? 0);
        $frequency = $terms['frequency'] ?? 'monthly';
        $startDate = Carbon::parse($contract->start_date);

        $year = $startDate->format('Y');
        $loanNumber = "LN-{$year}-".str_pad((string) SequenceService::next('loan_number'), 5, '0', STR_PAD_LEFT);

        $loan = Loan::create([
            'loan_number' => $loanNumber,
            'customer_id' => $contract->customer_id,
            'branch_id' => $contract->branch_id,
            'staff_id' => $contract->customer?->staff_id,
            'principal_amount' => (string) $contract->principal_amount,
            'service_charge_amount' => (string) $contract->profit_amount,
            'total_payable_amount' => (string) $contract->total_payable_amount,
            'installment_amount' => '0',
            'number_of_installments' => $count,
            'frequency' => $frequency,
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $contract->end_date ?? $startDate->copy()->addDays(match ($frequency) {
                'biweekly' => $count * 14,
                'monthly' => $count * 30,
                default => $count * 7,
            })->format('Y-m-d'),
            'disbursed_at' => now(),
            'cached_outstanding' => (string) $contract->total_payable_amount,
            'cached_total_paid' => '0.00',
            'status' => 'active',
            'purpose' => "Murabaha contract {$contract->reference} ({$application->reference})",
            'financing_contract_id' => $contract->id,
            'product' => 'murabaha',
            'created_by' => $actor->id,
        ]);

        // Exact-remainder schedule — generated rows are authoritative, so sync
        // the cosmetic per-instalment cache from them rather than rounding here.
        LoanScheduleGenerator::generate($loan);
        $first = $loan->installments()->where('installment_number', 1)->first();
        $loan->update(['installment_amount' => $first?->expected_amount ?? '0']);

        $glMeta = [
            'payment_type' => 'other',
            'branch_id' => $contract->branch_id,
            'entry_date' => $startDate,
            'actor' => $actor,
        ];
        // Dr Murabaha Receivable (cost) / Cr Murabaha Inventory (cost):
        // the inventory acquired at purchase leaves the books at cost.
        PostingService::postEvent(PostingService::EVENT_MURABAHA_SALE_COST, Loan::class, $loan->id,
            (string) $contract->principal_amount, $glMeta + ['memo' => "Murabaha sale {$contract->reference} — cost"]);
        // Dr Murabaha Receivable (profit) / Cr Deferred Murabaha Profit:
        // the agreed profit is deferred and recognized per the approved policy.
        if (bccomp((string) $contract->profit_amount, '0', 4) > 0) {
            PostingService::postEvent(PostingService::EVENT_MURABAHA_SALE_PROFIT, Loan::class, $loan->id,
                (string) $contract->profit_amount, $glMeta + ['memo' => "Murabaha sale {$contract->reference} — deferred profit"]);
        }

        return $loan;
    }
}
