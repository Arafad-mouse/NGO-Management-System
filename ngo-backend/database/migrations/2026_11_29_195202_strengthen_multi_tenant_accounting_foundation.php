<?php

use App\Models\Organization;
use App\Services\AccountingProvisioningService;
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
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('accounting_status', 24)->default('pending')->index();
            $table->string('primary_currency', 5)->nullable()->change();
        });

        Schema::create('journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 80);
            $table->string('type', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
            $table->unique(['organization_id', 'id']);
        });

        Schema::table('account_mappings', function (Blueprint $table): void {
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->dropUnique('account_mappings_event_payment_type_unique');
        });
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->foreignId('journal_id')->nullable()->constrained('journals')->restrictOnDelete();
            $table->dropUnique('journal_entries_journal_number_unique');
            $table->dropUnique('journal_entries_source_type_source_id_event_unique');
        });
        Schema::table('chart_of_accounts', function (Blueprint $table): void {
            $table->dropUnique('chart_of_accounts_code_unique');
        });
        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->dropUnique('accounting_periods_name_unique');
        });
        $this->assertNoDuplicates('account_mappings', ['organization_id', 'event', 'payment_type']);
        $this->assertNoDuplicates('chart_of_accounts', ['organization_id', 'code']);
        $this->assertNoDuplicates('accounting_periods', ['organization_id', 'name']);
        $this->assertNoDuplicates('journal_entries', ['organization_id', 'source_type', 'source_id', 'event']);
        Schema::table('account_mappings', function (Blueprint $table): void {
            $table->unique(['organization_id', 'event', 'payment_type']);
        });
        Schema::table('chart_of_accounts', function (Blueprint $table): void {
            $table->unique(['organization_id', 'code']);
        });
        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->unique(['organization_id', 'name']);
        });
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->unique(['organization_id', 'source_type', 'source_id', 'event']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_journal_entries_guard ON journal_entries');
        }

        $provisioning = app(AccountingProvisioningService::class);
        foreach (DB::table('organizations')->orderBy('id')->pluck('id') as $organizationId) {
            $provisioning->provision(Organization::findOrFail($organizationId));
        }
        $this->assertNoDuplicates('journal_entries', ['organization_id', 'journal_id', 'journal_number']);

        foreach (['branches', 'chart_of_accounts', 'accounting_periods', 'account_mappings', 'journal_entries', 'journal_lines', 'fx_rates'] as $tableName) {
            if (DB::table($tableName)->whereNull('organization_id')->exists()) {
                throw new RuntimeException("Tenant accounting collision report: {$tableName} still has rows without an organization.");
            }
        }
        Schema::table('organizations', function (Blueprint $table): void {
            $table->string('primary_currency', 5)->default('SLSH')->nullable(false)->change();
            $table->foreign('primary_currency')->references('code')->on('currencies')->restrictOnDelete();
        });
        Schema::table('account_mappings', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_id')->nullable(false)->change();
        });
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_id')->nullable(false)->change();
        });
        foreach (['branches', 'chart_of_accounts', 'accounting_periods', 'account_mappings', 'journal_entries', 'journal_lines', 'fx_rates'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('organization_id')->nullable(false)->change();
            });
        }

        Schema::table('chart_of_accounts', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id']);
        });
        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id']);
        });
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->unique(['organization_id', 'journal_id', 'journal_number']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'journal_id'], 'journal_entries_tenant_journal_fk')
                ->references(['organization_id', 'id'])->on('journals')->restrictOnDelete();
            $table->foreign(['organization_id', 'period_id'], 'journal_entries_tenant_period_fk')
                ->references(['organization_id', 'id'])->on('accounting_periods')->restrictOnDelete();
        });
        Schema::table('account_mappings', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'debit_account_id'], 'account_mappings_tenant_debit_fk')
                ->references(['organization_id', 'id'])->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'credit_account_id'], 'account_mappings_tenant_credit_fk')
                ->references(['organization_id', 'id'])->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_id'], 'account_mappings_tenant_journal_fk')
                ->references(['organization_id', 'id'])->on('journals')->restrictOnDelete();
        });
        Schema::table('chart_of_accounts', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'parent_id'], 'chart_accounts_tenant_parent_fk')
                ->references(['organization_id', 'id'])->on('chart_of_accounts')->restrictOnDelete();
        });
        Schema::table('branches', function (Blueprint $table): void {
            $table->unique(['organization_id', 'id']);
        });
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'reverses_id'], 'journal_entries_tenant_reversal_fk')
                ->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'], 'journal_entries_tenant_branch_fk')
                ->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
        });
        Schema::table('journal_lines', function (Blueprint $table): void {
            $table->foreign(['organization_id', 'journal_entry_id'], 'journal_lines_tenant_entry_fk')
                ->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['organization_id', 'account_id'], 'journal_lines_tenant_account_fk')
                ->references(['organization_id', 'id'])->on('chart_of_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'branch_id'], 'journal_lines_tenant_branch_fk')
                ->references(['organization_id', 'id'])->on('branches')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER trg_journal_entries_guard
  BEFORE UPDATE OR DELETE ON journal_entries
  FOR EACH ROW EXECUTE FUNCTION journal_entry_guard();

CREATE OR REPLACE FUNCTION journal_tenant_fields_guard() RETURNS trigger AS $$
BEGIN
  IF OLD.status IN ('posted', 'reversed')
     AND (NEW.organization_id IS DISTINCT FROM OLD.organization_id
       OR NEW.journal_id IS DISTINCT FROM OLD.journal_id) THEN
    RAISE EXCEPTION 'posted journal tenant and journal are immutable';
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_journal_tenant_fields_guard
  BEFORE UPDATE OF organization_id, journal_id ON journal_entries
  FOR EACH ROW EXECUTE FUNCTION journal_tenant_fields_guard();
SQL);
        }

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Tenant accounting constraints cannot be safely reverted after organization provisioning.');
    }

    private function assertNoDuplicates(string $table, array $columns): void
    {
        $query = DB::table($table)
            ->select($columns)
            ->selectRaw('COUNT(*) as duplicate_count')
            ->groupBy($columns)
            ->havingRaw('COUNT(*) > 1');

        foreach (['source_type', 'source_id'] as $nullableSourceColumn) {
            if (in_array($nullableSourceColumn, $columns, true)) {
                $query->whereNotNull($nullableSourceColumn);
            }
        }
        $duplicates = $query->limit(20)->get();

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException(
                "Tenant accounting collision report for {$table}: ".$duplicates->toJson()
            );
        }
    }
};
