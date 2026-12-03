<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the Murabaha chart accounts and configurable accounting-event mappings
 * into every existing organization's chart. New organizations inherit them
 * through template-based provisioning (which copies the chart wholesale).
 *
 * Proposed mappings — subject to institutional accounting and Sharia review:
 *   murabaha_asset_purchase     Dr 1110 Murabaha Inventory      / Cr cash-clearing account
 *   murabaha_sale_cost          Dr 1120 Murabaha Receivables    / Cr 1110 Murabaha Inventory
 *   murabaha_sale_profit        Dr 1120 Murabaha Receivables    / Cr 2040 Deferred Murabaha Profit
 *   murabaha_repayment          Dr cash-clearing account        / Cr 1120 Murabaha Receivables
 *   murabaha_profit_recognition Dr 2040 Deferred Murabaha Profit/ Cr 4030 Murabaha Income
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = [
            ['1110', 'Murabaha Inventory', 'asset', '1000'],
            ['1120', 'Murabaha Receivables', 'asset', '1000'],
            ['2040', 'Deferred Murabaha Profit', 'liability', '2000'],
            ['4030', 'Murabaha Income', 'income', '4000'],
        ];

        $mappings = [
            // event, payment_type, debit code, credit code
            ['murabaha_asset_purchase', 'cash', '1110', '1010'],
            ['murabaha_asset_purchase', 'mobile_banking', '1110', '1020'],
            ['murabaha_asset_purchase', 'bank', '1110', '1030'],
            ['murabaha_asset_purchase', 'other', '1110', '1050'],
            ['murabaha_asset_purchase', '', '1110', '1010'],
            ['murabaha_sale_cost', '', '1120', '1110'],
            ['murabaha_sale_profit', '', '1120', '2040'],
            ['murabaha_repayment', 'cash', '1010', '1120'],
            ['murabaha_repayment', 'mobile_banking', '1020', '1120'],
            ['murabaha_repayment', 'bank', '1030', '1120'],
            ['murabaha_repayment', 'other', '1050', '1120'],
            ['murabaha_repayment', '', '1010', '1120'],
            ['murabaha_profit_recognition', '', '2040', '4030'],
        ];

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            $idsByCode = [];
            foreach (DB::table('chart_of_accounts')->where('organization_id', $organizationId)->get(['id', 'code']) as $row) {
                $idsByCode[$row->code] = $row->id;
            }

            foreach ($accounts as [$code, $name, $type, $parentCode]) {
                if (isset($idsByCode[$code])) {
                    continue;
                }
                $idsByCode[$code] = DB::table('chart_of_accounts')->insertGetId([
                    'organization_id' => $organizationId,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'currency' => null,
                    'parent_id' => $idsByCode[$parentCode] ?? null,
                    'is_postable' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Mappings reference journals for grouping; reuse the same journal
            // the organization's existing loan events use, falling back to none.
            $journalId = DB::table('account_mappings')
                ->where('organization_id', $organizationId)
                ->whereNotNull('journal_id')
                ->value('journal_id');

            foreach ($mappings as [$event, $paymentType, $debitCode, $creditCode]) {
                $exists = DB::table('account_mappings')
                    ->where('organization_id', $organizationId)
                    ->where('event', $event)
                    ->where('payment_type', $paymentType)
                    ->exists();
                if ($exists || ! isset($idsByCode[$debitCode], $idsByCode[$creditCode])) {
                    continue;
                }
                DB::table('account_mappings')->insert([
                    'organization_id' => $organizationId,
                    'event' => $event,
                    'payment_type' => $paymentType,
                    'debit_account_id' => $idsByCode[$debitCode],
                    'credit_account_id' => $idsByCode[$creditCode],
                    'journal_id' => $journalId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('account_mappings')->whereIn('event', [
            'murabaha_asset_purchase', 'murabaha_sale_cost', 'murabaha_sale_profit',
            'murabaha_repayment', 'murabaha_profit_recognition',
        ])->delete();
        DB::table('chart_of_accounts')->whereIn('code', ['1110', '1120', '2040', '4030'])
            ->whereIn('name', ['Murabaha Inventory', 'Murabaha Receivables', 'Deferred Murabaha Profit', 'Murabaha Income'])
            ->delete();
    }
};
