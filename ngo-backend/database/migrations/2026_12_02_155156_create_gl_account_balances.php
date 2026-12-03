<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Balance projections per (organization, account, period, branch, currency) —
 * Sarraf's V055 adapted for the tenant-scoped GL. Updated transactionally at
 * post time by the posting engine; reports read the projection instead of
 * aggregating journal lines. opening/closing are functional (base) amounts so
 * the carry-forward chain is single-currency; period movement is tracked in
 * both transaction and base amounts. branch_id NULL = organization-level.
 * Backfilled from existing posted lines with opening = 0 for the earliest
 * period per key and lazy carry-forward from then on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gl_account_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->foreignId('period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('currency', 5);
            $table->decimal('opening_base_debit', 19, 4)->default(0);
            $table->decimal('opening_base_credit', 19, 4)->default(0);
            $table->decimal('period_debit', 19, 4)->default(0);
            $table->decimal('period_credit', 19, 4)->default(0);
            $table->decimal('period_base_debit', 19, 4)->default(0);
            $table->decimal('period_base_credit', 19, 4)->default(0);
            $table->decimal('closing_base_debit', 19, 4)->default(0);
            $table->decimal('closing_base_credit', 19, 4)->default(0);
            $table->timestamps();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX uq_gl_account_balances_dims ON gl_account_balances (organization_id, account_id, period_id, branch_id, currency) NULLS NOT DISTINCT');
        } else {
            Schema::table('gl_account_balances', function (Blueprint $table) {
                $table->unique(['organization_id', 'account_id', 'period_id', 'branch_id', 'currency'], 'uq_gl_account_balances_dims');
            });
        }

        // Backfill period movement from posted lines. Opening/closing are left
        // at zero here — the first posting per key applies lazy carry-forward,
        // and historically accurate openings are rebuilt by closing = opening +
        // movement once periods start closing in order.
        DB::statement(<<<'SQL'
            INSERT INTO gl_account_balances
                (organization_id, account_id, period_id, branch_id, currency,
                 opening_base_debit, opening_base_credit, period_debit, period_credit,
                 period_base_debit, period_base_credit, closing_base_debit, closing_base_credit,
                 created_at, updated_at)
            SELECT je.organization_id, jl.account_id, je.period_id, jl.branch_id, jl.currency,
                 0, 0,
                 SUM(jl.debit), SUM(jl.credit),
                 SUM(jl.base_debit), SUM(jl.base_credit),
                 SUM(jl.base_debit), SUM(jl.base_credit),
                 CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM journal_lines jl
            JOIN journal_entries je ON je.id = jl.journal_entry_id
            WHERE je.status IN ('posted', 'reversed') AND je.period_id IS NOT NULL AND jl.currency IS NOT NULL
            GROUP BY je.organization_id, jl.account_id, je.period_id, jl.branch_id, jl.currency
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('gl_account_balances');
    }
};
