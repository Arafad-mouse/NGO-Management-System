<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database-enforced tenant-aware identity uniqueness (audit finding: uniqueness
 * was validation-only, leaving a race between concurrent KYC verifications).
 * Phone is unique per organization; NID is unique per organization when present.
 * PostgreSQL treats NULLs as distinct, so nullable NIDs never collide.
 *
 * Preflight: if existing rows violate either rule the migration fails instead of
 * silently merging or dropping data — resolve duplicates manually first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customers')) {
            return;
        }

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS customers_org_phone_unique ON customers (organization_id, phone)');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS customers_org_nid_unique ON customers (organization_id, nid) WHERE nid IS NOT NULL');
        } else {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS customers_org_phone_unique ON customers (organization_id, phone)');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS customers_org_nid_unique ON customers (organization_id, nid)');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS customers_org_phone_unique');
        DB::statement('DROP INDEX IF EXISTS customers_org_nid_unique');
    }
};
