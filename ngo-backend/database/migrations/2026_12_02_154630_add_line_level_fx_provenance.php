<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Line-level FX provenance: every journal line freezes the currency it is
 * denominated in and the rate that produced its functional (base) amounts —
 * provenance is never a live lookup. Entries are still single-currency today:
 * the columns are populated from the entry's conversion, except base-only FX
 * residual legs, which are functional-currency legs by definition.
 * shortcut: mixed-currency entries (treasury exchange) need per-currency
 * balancing validation plus a relaxed balanced-trigger; upgrade when treasury
 * posting arrives.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->string('currency', 5)->nullable()->after('credit');
            $table->decimal('fx_rate', 18, 8)->nullable()->after('currency');
        });

        // Backfill from the parent entry; base-only residual legs take the
        // organization's functional currency at rate 1.
        DB::statement(<<<'SQL'
            UPDATE journal_lines
            SET currency = je.currency, fx_rate = je.fx_rate
            FROM journal_entries je
            WHERE journal_lines.journal_entry_id = je.id
        SQL);
        DB::statement(<<<'SQL'
            UPDATE journal_lines
            SET currency = o.primary_currency, fx_rate = 1
            FROM journal_entries je
            JOIN organizations o ON o.id = je.organization_id
            WHERE journal_lines.journal_entry_id = je.id
              AND journal_lines.debit = 0 AND journal_lines.credit = 0
        SQL);
    }

    public function down(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropColumn(['currency', 'fx_rate']);
        });
    }
};
