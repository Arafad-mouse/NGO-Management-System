<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal period management: adds locked to the status set (open -> closed ->
 * locked; closed -> open only through authorized reopen) and a per-organization
 * no-overlap exclusion constraint. Periods use inclusive end dates, so the
 * range type is constructed with both bounds inclusive. Sqlite has no exclusion
 * constraints — the service layer validates overlap there; Postgres is the
 * backstop that cannot be bypassed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE accounting_periods DROP CONSTRAINT accounting_periods_status_check');
            DB::statement("ALTER TABLE accounting_periods ADD CONSTRAINT accounting_periods_status_check CHECK (status IN ('open','closed','locked'))");
            DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
            DB::statement(<<<'SQL'
                ALTER TABLE accounting_periods
                ADD CONSTRAINT ex_accounting_periods_no_overlap EXCLUDE USING gist (
                    organization_id WITH =,
                    daterange(start_date, end_date, '[]') WITH &&
                )
            SQL);
        } else {
            Schema::table('accounting_periods', function ($table) {
                $table->string('status', 10)->default('open')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE accounting_periods DROP CONSTRAINT IF EXISTS ex_accounting_periods_no_overlap');
            DB::statement('ALTER TABLE accounting_periods DROP CONSTRAINT accounting_periods_status_check');
            DB::statement("ALTER TABLE accounting_periods ADD CONSTRAINT accounting_periods_status_check CHECK (status IN ('open','closed'))");
        }
    }
};
