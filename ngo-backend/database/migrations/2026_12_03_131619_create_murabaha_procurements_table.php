<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('murabaha_procurements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_contract_id')->unique()->constrained()->restrictOnDelete();

            // Supplier and asset — pre-filled from the approved application payload.
            $table->string('supplier_name', 200);
            $table->string('supplier_contact', 120)->nullable();
            $table->string('supplier_invoice_ref', 120)->nullable();
            $table->string('quotation_ref', 120)->nullable();
            $table->text('asset_description')->nullable();
            $table->decimal('purchase_cost', 19, 4);

            // Institution purchase and supplier settlement.
            $table->timestamp('purchased_at')->nullable();
            $table->foreignId('purchase_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('supplier_settled_at')->nullable();
            $table->string('supplier_settlement_reference', 120)->nullable();
            $table->decimal('supplier_settlement_amount', 19, 4)->nullable();
            $table->foreignId('supplier_settled_by')->nullable()->constrained('users')->nullOnDelete();

            // Ownership and possession evidence — the Sharia gate before resale.
            // Each is a JSON map of evidence key => uploaded document metadata.
            $table->json('ownership_evidence')->nullable();
            $table->json('possession_evidence')->nullable();
            $table->timestamp('ownership_verified_at')->nullable();
            $table->foreignId('ownership_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('possession_verified_at')->nullable();
            $table->foreignId('possession_verified_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('status', 40)->default('pending')->index();
            $table->timestamps();

            $table->index(['organization_id', 'branch_id', 'status']);
        });

        // Tenant-owned table: born with the same RLS posture as every other
        // (see 2026_12_02_170000). No-op outside pgsql.
        if (DB::getDriverName() === 'pgsql') {
            $table = 'murabaha_procurements';
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO easy_mfi_app");
            DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO easy_mfi_app");
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement(<<<SQL
                CREATE POLICY tenant_isolation ON {$table}
                USING (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
                WITH CHECK (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('murabaha_procurements');
    }
};
