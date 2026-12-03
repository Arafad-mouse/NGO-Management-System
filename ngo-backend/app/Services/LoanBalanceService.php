<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Support\OrganizationContext;
use Illuminate\Support\Facades\DB;

class LoanBalanceService
{
    public static function getOutstanding(Loan $loan): string
    {
        $totalPaid = self::getTotalPaid($loan);
        $totalPayable = (string) $loan->total_payable_amount;

        return bcsub($totalPayable, $totalPaid, 2);
    }

    public static function getTotalPaid(Loan $loan): string
    {
        $sum = DB::table('collection_allocations')
            ->join('collections', 'collections.id', '=', 'collection_allocations.collection_id')
            ->where('collection_allocations.organization_id', app(OrganizationContext::class)->id())
            ->where('collections.organization_id', app(OrganizationContext::class)->id())
            ->where('collections.status', 'completed')
            ->where('collection_allocations.type', 'loan')
            ->where('collection_allocations.loan_id', $loan->id)
            ->sum('collection_allocations.amount');

        return number_format((float) ($sum ?? 0), 2, '.', '');
    }

    public static function getInstallmentPaid(LoanInstallment $installment): string
    {
        $sum = DB::table('collection_allocations')
            ->join('collections', 'collections.id', '=', 'collection_allocations.collection_id')
            ->where('collection_allocations.organization_id', app(OrganizationContext::class)->id())
            ->where('collections.organization_id', app(OrganizationContext::class)->id())
            ->where('collections.status', 'completed')
            ->where('collection_allocations.type', 'loan')
            ->where('collection_allocations.loan_installment_id', $installment->id)
            ->sum('collection_allocations.amount');

        return number_format((float) ($sum ?? 0), 2, '.', '');
    }

    public static function getInstallmentRemaining(LoanInstallment $installment): string
    {
        $paid = self::getInstallmentPaid($installment);
        $expected = (string) $installment->expected_amount;

        return bcsub($expected, $paid, 2);
    }
}
