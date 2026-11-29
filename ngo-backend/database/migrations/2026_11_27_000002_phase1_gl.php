<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ---- Reference data ----
        Schema::create('currencies', function (Blueprint $table) {
            $table->string('code', 5)->primary();
            $table->string('name', 60);
            $table->boolean('is_functional')->default(false);
        });

        Schema::create('fx_rates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('from_ccy', 5);
            $table->string('to_ccy', 5);
            $table->decimal('rate', 18, 8);
            $table->date('rate_date');
            $table->string('source', 60)->nullable();
            $table->timestamps();
            $table->index(['from_ccy', 'to_ccy', 'rate_date']);
        });

        // ---- Chart of accounts ----
        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('code', 20)->unique();
            $table->string('name', 120);
            $table->enum('type', ['asset', 'liability', 'equity', 'income', 'expense'])->index();
            $table->string('currency', 5)->nullable(); // null = any currency
            $table->foreignId('parent_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->boolean('is_postable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('name', 50)->unique();
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        // event + payment_type ('' = default) -> debit/credit GL accounts
        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('event', 50);
            $table->string('payment_type', 30)->default('');
            $table->foreignId('debit_account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->foreignId('credit_account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['event', 'payment_type']);
        });

        // ---- Journals ----
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('journal_number', 30)->unique();
            $table->string('event', 50)->index();
            $table->date('entry_date')->index();
            $table->foreignId('period_id')->constrained('accounting_periods')->restrictOnDelete();
            $table->string('currency', 5);                 // transaction currency
            $table->decimal('fx_rate', 18, 8)->default(1); // snapshot txn -> functional
            $table->text('memo')->nullable();
            $table->string('source_type', 60)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->enum('status', ['posting', 'posted', 'reversed'])->default('posting')->index();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reverses_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['source_type', 'source_id', 'event']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->decimal('base_debit', 15, 2)->default(0);  // functional currency
            $table->decimal('base_credit', 15, 2)->default(0);
            $table->timestamps();
            $table->index('account_id');
        });

        // A line is either one-sided in transaction currency, or a base-only FX residual leg.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_amount_xor CHECK (debit >= 0 AND credit >= 0 AND base_debit >= 0 AND base_credit >= 0 AND (((debit > 0) <> (credit > 0)) OR (debit = 0 AND credit = 0 AND ((base_debit > 0) <> (base_credit > 0)))))');
        }

        // ---- Reversal maker-checker ----
        Schema::create('reversal_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->string('target_type', 40);   // collection | journal_entry
            $table->unsignedBigInteger('target_id');
            $table->text('reason');
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['target_type', 'target_id']);
        });
        DB::statement("CREATE UNIQUE INDEX reversal_requests_one_pending ON reversal_requests (target_type, target_id) WHERE status = 'pending'");

        // Recognized portion of unearned service charge per loan (revenue recognition cache).
        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('cached_charge_recognized', 15, 2)->default(0)->after('cached_total_paid');
        });

        // ---- Postgres: enforce immutability + balance at the DB boundary ----
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION journal_entry_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    RAISE EXCEPTION 'journal_entries are immutable; post a reversal journal instead';
  END IF;
  -- Allowed transitions: posting->posted, posted->reversed; all financial fields frozen.
  IF (OLD.status = 'posting' AND NEW.status = 'posted')
     OR (OLD.status = 'posted' AND NEW.status = 'reversed') THEN
    IF NEW.journal_number = OLD.journal_number
       AND NEW.event = OLD.event
       AND NEW.entry_date = OLD.entry_date
       AND NEW.period_id = OLD.period_id
       AND NEW.currency = OLD.currency
       AND NEW.fx_rate = OLD.fx_rate
       AND NEW.source_type IS NOT DISTINCT FROM OLD.source_type
       AND NEW.source_id IS NOT DISTINCT FROM OLD.source_id
       AND NEW.branch_id IS NOT DISTINCT FROM OLD.branch_id
       AND NEW.reverses_id IS NOT DISTINCT FROM OLD.reverses_id
    THEN
      RETURN NEW;
    END IF;
  END IF;
  RAISE EXCEPTION 'posted journal_entries are immutable; post a reversal journal instead';
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_journal_entries_guard
  BEFORE UPDATE OR DELETE ON journal_entries
  FOR EACH ROW EXECUTE FUNCTION journal_entry_guard();

CREATE OR REPLACE FUNCTION journal_line_guard() RETURNS trigger AS $$
DECLARE s text;
BEGIN
  IF TG_OP = 'INSERT' THEN
    SELECT status INTO s FROM journal_entries WHERE id = NEW.journal_entry_id;
    IF s IS DISTINCT FROM 'posting' THEN
      RAISE EXCEPTION 'cannot add lines to a posted journal';
    END IF;
    RETURN NEW;
  END IF;
  SELECT status INTO s FROM journal_entries WHERE id = OLD.journal_entry_id;
  IF s IS DISTINCT FROM 'posting' THEN
    RAISE EXCEPTION 'journal_lines of a posted journal are immutable';
  END IF;
  RETURN COALESCE(NEW, OLD);
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_journal_lines_guard
  BEFORE INSERT OR UPDATE OR DELETE ON journal_lines
  FOR EACH ROW EXECUTE FUNCTION journal_line_guard();

CREATE OR REPLACE FUNCTION assert_journal_balanced() RETURNS trigger AS $$
DECLARE jid bigint; n int; d numeric; c numeric; bd numeric; bc numeric;
BEGIN
  jid := COALESCE(NEW.journal_entry_id, OLD.journal_entry_id);
  SELECT COUNT(*), COALESCE(SUM(debit),0), COALESCE(SUM(credit),0),
         COALESCE(SUM(base_debit),0), COALESCE(SUM(base_credit),0)
    INTO n, d, c, bd, bc FROM journal_lines WHERE journal_entry_id = jid;
  IF n < 2 OR d <> c OR bd <> bc THEN
    RAISE EXCEPTION 'journal % is not balanced (debits=%, credits=%, base_debits=%, base_credits=%)', jid, d, c, bd, bc;
  END IF;
  RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER trg_journal_lines_balance
  AFTER INSERT OR UPDATE OR DELETE ON journal_lines
  DEFERRABLE INITIALLY DEFERRED
  FOR EACH ROW EXECUTE FUNCTION assert_journal_balanced();

CREATE OR REPLACE FUNCTION assert_journal_entry_balanced() RETURNS trigger AS $$
DECLARE n int; d numeric; c numeric; bd numeric; bc numeric;
BEGIN
  SELECT COUNT(*), COALESCE(SUM(debit),0), COALESCE(SUM(credit),0),
         COALESCE(SUM(base_debit),0), COALESCE(SUM(base_credit),0)
    INTO n, d, c, bd, bc FROM journal_lines WHERE journal_entry_id = NEW.id;
  IF n < 2 OR d <> c OR bd <> bc THEN
    RAISE EXCEPTION 'journal % is not balanced', NEW.id;
  END IF;
  RETURN NULL;
END;
$$ LANGUAGE plpgsql;

CREATE CONSTRAINT TRIGGER trg_journal_entries_balance
  AFTER UPDATE ON journal_entries
  DEFERRABLE INITIALLY DEFERRED
  FOR EACH ROW WHEN (NEW.status = 'posted')
  EXECUTE FUNCTION assert_journal_entry_balanced();
SQL);
        }

        $this->seed();
    }

    private function seed(): void
    {
        DB::table('currencies')->insert([
            ['code' => 'SLSH', 'name' => 'Somaliland Shilling', 'is_functional' => true],
            ['code' => 'USD',  'name' => 'US Dollar',           'is_functional' => false],
        ]);

        DB::table('accounting_periods')->insert([
            ['name' => 'FY-2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'FY-2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $parents = [
            '1000' => ['Assets',      'asset'],
            '2000' => ['Liabilities', 'liability'],
            '3000' => ['Equity',      'equity'],
            '4000' => ['Income',      'income'],
            '5000' => ['Expenses',    'expense'],
        ];
        $parentIds = [];
        foreach ($parents as $code => [$name, $type]) {
            $parentIds[$code] = DB::table('chart_of_accounts')->insertGetId([
                'code' => $code, 'name' => $name, 'type' => $type,
                'is_postable' => false, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $accounts = [
            ['1010', 'Cash on Hand',                    'asset',  '1000'],
            ['1020', 'Mobile Money Clearing',           'asset',  '1000'],
            ['1030', 'Bank',                            'asset',  '1000'],
            ['1040', 'Cash In Transit',                 'asset',  '1000'],
            ['1050', 'Other Payment Clearing',          'asset',  '1000'],
            ['1100', 'Loans Receivable',                'asset',  '1000'],
            ['2010', 'Member Savings Deposits',         'liability', '2000'],
            ['2020', 'Unearned Service Charge',         'liability', '2000'],
            ['2030', 'Suspense / Opening Reconciliation','liability', '2000'],
            ['3010', 'Opening Balance Equity',          'equity', '3000'],
            ['4010', 'Service Charge Income',           'income', '4000'],
            ['4020', 'FX Gain',                         'income', '4000'],
            ['5010', 'FX Loss',                         'expense','5000'],
            ['5020', 'Cash Over/Short',                 'expense','5000'],
        ];
        $acctIds = [];
        foreach ($accounts as [$code, $name, $type, $parent]) {
            $acctIds[$code] = DB::table('chart_of_accounts')->insertGetId([
                'code' => $code, 'name' => $name, 'type' => $type,
                'parent_id' => $parentIds[$parent],
                'is_postable' => true, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $mappings = [
            // event, payment_type ('' = default), debit acct code, credit acct code
            ['loan_disbursement',             'cash',           '1100', '1010'],
            ['loan_disbursement',             'mobile_banking', '1100', '1020'],
            ['loan_disbursement',             'bank',           '1100', '1030'],
            ['loan_disbursement',             'other',          '1100', '1050'],
            ['loan_disbursement',             '',               '1100', '1010'],
            ['service_charge_at_disbursement','',               '1100', '2020'],
            ['loan_repayment',                'cash',           '1010', '1100'],
            ['loan_repayment',                'mobile_banking', '1020', '1100'],
            ['loan_repayment',                'bank',           '1030', '1100'],
            ['loan_repayment',                'other',          '1050', '1100'],
            ['loan_repayment',                '',               '1010', '1100'],
            ['savings_deposit',               'cash',           '1010', '2010'],
            ['savings_deposit',               'mobile_banking', '1020', '2010'],
            ['savings_deposit',               'bank',           '1030', '2010'],
            ['savings_deposit',               'other',          '1050', '2010'],
            ['savings_deposit',               '',               '1010', '2010'],
            ['savings_withdrawal',            'cash',           '2010', '1010'],
            ['savings_withdrawal',            'mobile_banking', '2010', '1020'],
            ['savings_withdrawal',            'bank',           '2010', '1030'],
            ['savings_withdrawal',            'other',          '2010', '1050'],
            ['savings_withdrawal',            '',               '2010', '1010'],
            ['service_charge_recognition',    '',               '2020', '4010'],
        ];
        foreach ($mappings as [$event, $pt, $dr, $cr]) {
            DB::table('account_mappings')->insert([
                'event' => $event, 'payment_type' => $pt,
                'debit_account_id' => $acctIds[$dr], 'credit_account_id' => $acctIds[$cr],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS trg_journal_entries_balance ON journal_entries;
DROP TRIGGER IF EXISTS trg_journal_lines_balance ON journal_lines;
DROP TRIGGER IF EXISTS trg_journal_lines_guard ON journal_lines;
DROP TRIGGER IF EXISTS trg_journal_entries_guard ON journal_entries;
DROP FUNCTION IF EXISTS assert_journal_entry_balanced;
DROP FUNCTION IF EXISTS assert_journal_balanced;
DROP FUNCTION IF EXISTS journal_line_guard;
DROP FUNCTION IF EXISTS journal_entry_guard;
SQL);
        }

        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('cached_charge_recognized');
        });
        Schema::dropIfExists('reversal_requests');
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('account_mappings');
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('chart_of_accounts');
        Schema::dropIfExists('fx_rates');
        Schema::dropIfExists('currencies');
    }
};
