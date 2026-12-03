<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widens every monetary column from decimal(15,2) to decimal(19,4) — the
 * precision Sarraf's ledger was validated at. FX conversion and profit
 * distribution produce fractional cents; at 2dp Postgres silently rounds them
 * on write. Widening is lossless for existing data. FX rate columns are
 * already (18,8) and stay unchanged. Ratios (ltv_percent) are not money.
 * Column modifiers must be restated: ->change() drops attributes it is not given.
 */
return new class extends Migration
{
    /** @return array<string, array<string, array{nullable?: bool, default?: mixed}>> */
    private function columns(): array
    {
        return [
            'savings_accounts' => [
                'cached_balance' => ['default' => 0],
                'monthly_contribution' => ['default' => 800],
            ],
            'loans' => [
                'principal_amount' => [],
                'service_charge_amount' => ['default' => 0],
                'total_payable_amount' => [],
                'installment_amount' => [],
                'cached_outstanding' => [],
                'cached_total_paid' => ['default' => 0],
                'cached_charge_recognized' => ['default' => 0],
            ],
            'loan_installments' => ['expected_amount' => []],
            'savings_transactions' => [
                'amount' => [],
                'balance_before' => [],
                'balance_after' => [],
            ],
            'collections' => [
                'total_amount' => [],
                'loan_balance_before' => ['nullable' => true],
                'loan_balance_after' => ['nullable' => true],
                'savings_balance_before' => ['nullable' => true],
                'savings_balance_after' => ['nullable' => true],
            ],
            'collection_allocations' => ['amount' => []],
            'users' => ['loan_approval_limit' => ['nullable' => true]],
            'journal_lines' => [
                'debit' => ['default' => 0],
                'credit' => ['default' => 0],
                'base_debit' => ['default' => 0],
                'base_credit' => ['default' => 0],
            ],
            'guarantees' => [
                'proposed_amount' => [],
                'approved_amount' => ['nullable' => true],
            ],
            'guarantor_consents' => ['coverage_amount' => ['nullable' => true]],
            'guarantee_approvals' => ['approved_amount' => ['nullable' => true]],
            'collateral_assets' => [
                'estimated_value' => ['nullable' => true],
                'assessed_value' => ['nullable' => true],
            ],
            'collateral_valuations' => [
                'estimated_value' => ['nullable' => true],
                'market_value' => ['nullable' => true],
                'assessed_value' => ['nullable' => true],
            ],
            'collateral_pledges' => [
                'financing_amount' => [],
                'collateral_value' => [],
            ],
            'financing_applications' => ['requested_amount' => []],
            'financing_contracts' => [
                'principal_amount' => [],
                'profit_amount' => ['default' => 0],
                'total_payable_amount' => [],
            ],
            'disbursements' => ['amount' => []],
            'recovery_activities' => ['promised_amount' => ['nullable' => true]],
        ];
    }

    public function up(): void
    {
        $this->alter(19, 4);
    }

    public function down(): void
    {
        $this->alter(15, 2);
    }

    private function alter(int $precision, int $scale): void
    {
        foreach ($this->columns() as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $precision, $scale) {
                foreach ($columns as $column => $modifiers) {
                    $definition = $blueprint->decimal($column, $precision, $scale);
                    if ($modifiers['nullable'] ?? false) {
                        $definition->nullable();
                    }
                    if (array_key_exists('default', $modifiers)) {
                        $definition->default($modifiers['default']);
                    }
                    $definition->change();
                }
            });
        }
    }
};
