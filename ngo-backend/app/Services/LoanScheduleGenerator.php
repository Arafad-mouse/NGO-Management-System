<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanInstallment;
use Carbon\Carbon;

class LoanScheduleGenerator
{
    /**
     * Generate weekly installment schedule for a loan.
     * Absorbs any remainder into the final installment.
     */
    public static function generate(Loan $loan): array
    {
        $totalPayable = (string) $loan->total_payable_amount;
        $numInstallments = (int) $loan->number_of_installments;
        $frequency = $loan->frequency; // weekly

        // Round-half-up base instalment (bcdiv truncates; adding half a cent at
        // 3dp then truncating at 2dp is bcmath round-half-up), with the final
        // instalment absorbing the small downward remainder — e.g. 2240/12 is
        // eleven of 186.67 and a final 186.63, summing to exactly 2240.00.
        $baseInstallmentAmount = bcadd(bcdiv($totalPayable, (string) $numInstallments, 3), '0.005', 2);
        $totalBaseAllocated = bcmul($baseInstallmentAmount, (string) ($numInstallments - 1), 2);
        $lastInstallmentAmount = bcsub($totalPayable, $totalBaseAllocated, 2);

        $startDate = Carbon::parse($loan->start_date);
        $installments = [];

        for ($i = 1; $i <= $numInstallments; $i++) {
            $daysToAdd = match ($frequency) {
                'biweekly' => $i * 14,
                'monthly' => $i * 30,
                default => $i * 7,
            };

            $dueDate = $startDate->copy()->addDays($daysToAdd);
            $expectedAmount = ($i === $numInstallments) ? $lastInstallmentAmount : $baseInstallmentAmount;

            $installments[] = LoanInstallment::create([
                'loan_id' => $loan->id,
                'installment_number' => $i,
                'due_date' => $dueDate->format('Y-m-d'),
                'expected_amount' => $expectedAmount,
                'status' => 'pending',
                'paid_at' => null,
            ]);
        }

        return $installments;
    }
}
