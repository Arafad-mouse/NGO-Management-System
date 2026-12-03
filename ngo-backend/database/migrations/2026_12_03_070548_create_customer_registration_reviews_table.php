<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_registration_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('customer_registration_id')->constrained('customer_registrations')->restrictOnDelete();
            $table->string('from_status', 40);
            $table->string('to_status', 40);
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');
            $table->timestamps();

            $table->index(['customer_registration_id', 'reviewed_at'], 'registration_reviews_registration_idx');
        });

        // New tenant table created after the RLS rollout — apply the same policy
        // pattern as 2026_12_02_170000 when the restricted role exists.
        if (DB::getDriverName() === 'pgsql'
            && DB::selectOne("SELECT 1 FROM pg_roles WHERE rolname = 'easy_mfi_app'")) {
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON customer_registration_reviews TO easy_mfi_app');
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE customer_registration_reviews_id_seq TO easy_mfi_app');
            DB::statement('CREATE INDEX IF NOT EXISTS idx_customer_registration_reviews_org ON customer_registration_reviews (organization_id)');
            DB::statement('ALTER TABLE customer_registration_reviews ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE customer_registration_reviews FORCE ROW LEVEL SECURITY');
            DB::statement(<<<'SQL'
                CREATE POLICY tenant_isolation ON customer_registration_reviews
                USING (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
                WITH CHECK (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_registration_reviews');
    }
};
