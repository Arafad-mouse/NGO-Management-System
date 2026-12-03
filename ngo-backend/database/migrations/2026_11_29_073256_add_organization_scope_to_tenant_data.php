<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('clerk_user_id')->nullable()->unique();
            $table->string('phone', 30)->nullable()->change();
            $table->string('password')->nullable()->change();
        });

        $settings = DB::table('org_settings')->first();
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => $settings?->name ?? 'Legacy institution',
            'legal_name' => $settings?->name,
            'email' => $settings?->email,
            'phone' => $settings?->phone,
            'registration_number' => $settings?->registration_no,
            'address' => $settings?->address,
            'status' => 'active',
            'onboarding_status' => 'completed',
            'is_legacy' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tables = [
            'branches', 'customers', 'savings_accounts', 'savings_transactions', 'loans',
            'loan_installments', 'collections', 'collection_allocations', 'audit_logs',
            'customer_registrations', 'customer_registration_guarantors', 'org_settings',
            'fx_rates', 'chart_of_accounts', 'accounting_periods', 'account_mappings',
            'journal_entries', 'journal_lines', 'reversal_requests',
        ];

        foreach ($tables as $tableName) {
            if (! Schema::hasColumn($tableName, 'organization_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
                });
            } else {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
                });
            }

            DB::table($tableName)->whereNull('organization_id')->update(['organization_id' => $organizationId]);
        }

        DB::table('organization_memberships')->insertUsing(
            ['organization_id', 'user_id', 'application_role', 'status', 'joined_at', 'created_at', 'updated_at'],
            DB::table('users')->selectRaw(
                '? as organization_id, id as user_id, role as application_role, ? as status, CURRENT_TIMESTAMP as joined_at, CURRENT_TIMESTAMP as created_at, CURRENT_TIMESTAMP as updated_at',
                [$organizationId, 'active']
            )
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Organization-scoped rows cannot be safely reverted once tenants are active.
        throw new RuntimeException('Organization tenancy migration is irreversible after activation.');
    }
};
