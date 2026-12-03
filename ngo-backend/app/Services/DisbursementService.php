<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Disbursement;
use App\Models\FinancingApplication;
use App\Models\FinancingContract;
use App\Models\Loan;
use App\Models\MurabahaProcurement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DisbursementService
{
    /**
     * Create the contract shell + disbursement request for an approved application.
     * Financial terms are supplied by the officer and frozen into contract_terms.
     */
    public function request(array $data, User $actor): Disbursement
    {
        $application = FinancingApplication::with('customer')->findOrFail($data['financing_application_id']);

        // Mirror BasePolicy::sameBranch — non-admin actors may only request
        // disbursements for applications in their own branch.
        if (! $actor->isAdmin()
            && (! in_array($actor->role, ['manager', 'staff'], true)
                || $actor->branch_id === null
                || $actor->branch_id !== $application->branch_id)) {
            throw new InvalidArgumentException('You can only request disbursements for your own branch.');
        }

        if ($application->status !== 'approved') {
            throw new InvalidArgumentException("Application {$application->reference} is {$application->status}; only approved applications can be disbursed.");
        }

        if ($application->contract()->exists()) {
            throw new InvalidArgumentException("Application {$application->reference} already has a financing contract.");
        }

        $customer = $application->customer;
        if ($customer->kyc_status !== 'verified') {
            throw new InvalidArgumentException("Customer {$customer->name} KYC must be verified before disbursement.");
        }

        $product = $application->product;
        $this->assertTerms($product, $data);

        return DB::transaction(function () use ($application, $customer, $product, $data, $actor) {
            $year = Carbon::now('Asia/Dhaka')->format('Y');
            $contractRef = "CT-{$year}-".str_pad((string) SequenceService::next('contract_reference'), 5, '0', STR_PAD_LEFT);
            $disbNumber = "DSB-{$year}-".str_pad((string) SequenceService::next('disbursement_number'), 5, '0', STR_PAD_LEFT);

            $terms = $this->buildTerms($application, $data);

            $contract = FinancingContract::create([
                'branch_id' => $application->branch_id,
                'customer_id' => $customer->id,
                'financing_application_id' => $application->id,
                'reference' => $contractRef,
                'product' => $product,
                'status' => 'pending_disbursement',
                'contract_terms' => $terms,
                'principal_amount' => $data['principal_amount'],
                'profit_amount' => $data['profit_amount'] ?? '0.00',
                'total_payable_amount' => $data['total_payable_amount'],
                'currency_code' => $application->currency_code,
                'start_date' => $data['start_date'] ?? Carbon::now('Asia/Dhaka')->format('Y-m-d'),
                'end_date' => $data['end_date'] ?? null,
                'approved_by' => $application->decided_by,
            ]);

            if ($product === 'murabaha') {
                $payload = $application->product_payload ?? [];
                MurabahaProcurement::create([
                    'organization_id' => $application->organization_id,
                    'branch_id' => $application->branch_id,
                    'financing_contract_id' => $contract->id,
                    'supplier_name' => $payload['supplier'] ?? 'Unknown supplier',
                    'supplier_contact' => $payload['supplier_contact'] ?? null,
                    'quotation_ref' => $payload['supplier_quotation_ref'] ?? null,
                    'asset_description' => $payload['description'] ?? null,
                    'purchase_cost' => $data['principal_amount'],
                    'status' => 'pending',
                ]);
            }

            $disbursement = Disbursement::create([
                'branch_id' => $application->branch_id,
                'financing_contract_id' => $contract->id,
                'disbursement_number' => $disbNumber,
                'amount' => $data['principal_amount'],
                'currency_code' => $application->currency_code,
                'status' => 'pending_verification',
                'payment_channel' => $data['payment_channel'] ?? 'cash',
                'payment_reference' => $data['payment_reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);

            AuditLogger::record($actor, 'disbursement.requested', $disbursement, null, [
                'disbursement_number' => $disbNumber,
                'contract_reference' => $contractRef,
                'amount' => (string) $data['principal_amount'],
                'product' => $product,
            ]);

            return $disbursement->load('contract.customer');
        });
    }

    /**
     * Checker confirms the instruction. Maker can never authorize their own request.
     */
    public function authorize(Disbursement $disbursement, User $checker): Disbursement
    {
        $disbursement = Disbursement::whereKey($disbursement->id)->lockForUpdate()->firstOrFail();

        if ($disbursement->status !== 'pending_verification') {
            throw new InvalidArgumentException("Disbursement {$disbursement->disbursement_number} cannot be authorized from status {$disbursement->status}.");
        }

        if ((int) $disbursement->requested_by === (int) $checker->id) {
            throw new InvalidArgumentException('The requesting officer cannot authorize their own disbursement.');
        }

        $security = ReleaseSecurityGate::assertSatisfied($disbursement->contract->application, $disbursement->contract);

        $old = $disbursement->status;
        $disbursement->update([
            'status' => 'authorized',
            'authorized_by' => $checker->id,
            'authorized_at' => now(),
        ]);

        AuditLogger::record($checker, 'disbursement.authorized', $disbursement, ['status' => $old], ['status' => 'authorized', 'security' => $security]);

        return $disbursement;
    }

    /**
     * Execute the authorized payment: activate the contract and, for murabaha,
     * create the loan ledger + schedule + GL postings atomically.
     */
    public function execute(Disbursement $disbursement, User $actor): Disbursement
    {
        return DB::transaction(function () use ($disbursement, $actor) {
            $disbursement = Disbursement::with('contract.application')->whereKey($disbursement->id)->lockForUpdate()->firstOrFail();

            if ($disbursement->status === 'completed') {
                return $disbursement; // idempotent replay
            }

            if ($disbursement->status !== 'authorized') {
                throw new InvalidArgumentException("Disbursement {$disbursement->disbursement_number} must be authorized before execution (status {$disbursement->status}).");
            }

            $contract = $disbursement->contract;
            $application = $contract->application;
            $customer = $contract->customer;
            $terms = $contract->contract_terms ?? [];

            // A completed contract can never be disbursed twice.
            if ($contract->loan_id !== null || $contract->status === 'active') {
                throw new InvalidArgumentException("Contract {$contract->reference} has already been disbursed.");
            }

            ReleaseSecurityGate::assertSatisfied($application, $contract);

            $loan = null;
            if ($contract->product === 'murabaha') {
                // Genuine Murabaha: this payment settles the SUPPLIER, not the
                // customer. The receivable is only created later, at sale
                // execution, after ownership and possession are verified.
                $this->settleMurabahaSupplier($contract, $disbursement, $actor);
                $contract->update(['status' => 'purchased']);
            } elseif ($contract->product === 'ijara') {
                $this->generateIjaraSchedule($contract, $terms);
                $contract->update(['status' => 'active', 'activated_at' => now()]);
            } else {
                // musharaka: partnership terms only — no fixed debt schedule by design.
                $contract->update(['status' => 'active', 'activated_at' => now()]);
            }

            $disbursement->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            AuditLogger::record($actor, 'disbursement.completed', $disbursement, null, [
                'disbursement_number' => $disbursement->disbursement_number,
                'contract_reference' => $contract->reference,
                'loan_number' => $loan?->loan_number,
            ]);

            return $disbursement->fresh('contract.loan');
        });
    }

    public function fail(Disbursement $disbursement, User $actor, string $reason): Disbursement
    {
        if (! in_array($disbursement->status, ['pending_verification', 'authorized'], true)) {
            throw new InvalidArgumentException("Disbursement {$disbursement->disbursement_number} cannot fail from status {$disbursement->status}.");
        }

        $disbursement->update(['status' => 'failed', 'failure_reason' => $reason]);
        AuditLogger::record($actor, 'disbursement.failed', $disbursement, null, ['reason' => $reason]);

        return $disbursement;
    }

    public function cancel(Disbursement $disbursement, User $actor, string $reason): Disbursement
    {
        if (! in_array($disbursement->status, ['pending_verification', 'authorized'], true)) {
            throw new InvalidArgumentException("Disbursement {$disbursement->disbursement_number} cannot be cancelled from status {$disbursement->status}.");
        }

        $disbursement->update(['status' => 'cancelled', 'failure_reason' => $reason]);
        $disbursement->contract->update(['status' => 'cancelled']);
        AuditLogger::record($actor, 'disbursement.cancelled', $disbursement, null, ['reason' => $reason]);

        return $disbursement;
    }

    /**
     * Supplier settlement: the institution's cash leaves to the supplier, the
     * asset enters Murabaha inventory. Dr Murabaha Inventory / Cr Cash — the
     * customer is not a party to this transaction at all.
     */
    private function settleMurabahaSupplier(FinancingContract $contract, Disbursement $disbursement, User $actor): void
    {
        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->lockForUpdate()->first();
        if ($procurement === null) {
            throw new InvalidArgumentException("Contract {$contract->reference} has no procurement record; supplier settlement is impossible.");
        }
        if ($procurement->status !== 'pending') {
            throw new InvalidArgumentException("Procurement for {$contract->reference} is already {$procurement->status}.");
        }

        $cost = (string) $contract->principal_amount;
        $procurement->update([
            'purchased_at' => now(),
            'purchase_recorded_by' => $actor->id,
            'supplier_settled_at' => now(),
            'supplier_settlement_reference' => $disbursement->payment_reference ?? $disbursement->disbursement_number,
            'supplier_settlement_amount' => $cost,
            'supplier_settled_by' => $actor->id,
            'status' => 'purchased',
        ]);

        PostingService::postEvent(PostingService::EVENT_MURABAHA_ASSET_PURCHASE, MurabahaProcurement::class, $procurement->id, $cost, [
            'payment_type' => $disbursement->payment_channel ?? 'cash',
            'branch_id' => $contract->branch_id,
            'entry_date' => Carbon::parse($contract->start_date),
            'actor' => $actor,
            'memo' => "Murabaha asset purchase {$contract->reference} — supplier {$procurement->supplier_name}",
        ]);

        AuditLogger::record($actor, 'murabaha.supplier_settled', $procurement, null, [
            'status' => 'purchased', 'amount' => $cost,
        ]);
    }

    private function generateIjaraSchedule(FinancingContract $contract, array $terms): void
    {
        $payload = $contract->application->product_payload ?? [];
        $months = (int) ($payload['lease_duration_months'] ?? 0);
        $frequency = $payload['rental_frequency'] ?? 'monthly';
        $count = match ($frequency) {
            'weekly' => $months * 4,
            'biweekly' => (int) ceil($months * 2),
            default => $months,
        };
        if ($count < 1) {
            return;
        }

        $total = (float) $contract->total_payable_amount;
        $base = floor($total / $count);
        $start = Carbon::parse($contract->start_date);
        $step = match ($frequency) {
            'weekly' => 7, 'biweekly' => 14, default => 30
        };

        $schedule = [];
        for ($i = 1; $i <= $count; $i++) {
            $schedule[] = [
                'number' => $i,
                'due_date' => $start->copy()->addDays($i * $step)->format('Y-m-d'),
                'amount' => number_format($i === $count ? $total - ($base * ($count - 1)) : $base, 2, '.', ''),
            ];
        }

        $contract->contract_terms = array_merge($terms, ['schedule' => $schedule]);
        $contract->save();
    }

    private function assertTerms(string $product, array $data): void
    {
        $rules = [
            'principal_amount' => ['required', 'numeric', 'min:1'],
            'profit_amount' => ['nullable', 'numeric', 'min:0'],
            'total_payable_amount' => ['required', 'numeric', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'number_of_installments' => ['nullable', 'integer', 'min:1', 'max:520'],
            'frequency' => ['nullable', 'in:weekly,biweekly,monthly'],
            'payment_channel' => ['nullable', 'in:cash,bank,mobile_banking,other'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];

        if ($product === 'murabaha') {
            $rules['number_of_installments'] = ['required', 'integer', 'min:1', 'max:520'];
            $rules['frequency'] = ['required', 'in:weekly,biweekly,monthly'];
        } elseif ($product === 'ijara') {
            $rules['number_of_installments'] = ['nullable', 'integer', 'min:1', 'max:520'];
        }
        // musharaka: capital terms only, no repayment schedule.

        validator($data, $rules)->validate();

        $principal = (float) $data['principal_amount'];
        $profit = (float) ($data['profit_amount'] ?? 0);
        $total = (float) $data['total_payable_amount'];
        if (bccomp(number_format($principal + $profit, 2, '.', ''), number_format($total, 2, '.', ''), 2) !== 0) {
            throw new InvalidArgumentException('total_payable_amount must equal principal_amount + profit_amount.');
        }
    }

    private function buildTerms(FinancingApplication $application, array $data): array
    {
        return [
            'product_payload' => $application->product_payload,
            'requested_amount' => (string) $application->requested_amount,
            'number_of_installments' => $data['number_of_installments'] ?? null,
            'frequency' => $data['frequency'] ?? null,
            'entered_by' => 'disbursement_request',
        ];
    }
}
