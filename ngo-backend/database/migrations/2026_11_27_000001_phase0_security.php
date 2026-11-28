<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Widen users.role to include 'manager'; add per-user loan approval limit.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin','manager','staff','customer'))");
        } else {
            Schema::table('users', function (Blueprint $table) {
                $table->enum('role', ['admin', 'manager', 'staff', 'customer'])->change();
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->decimal('loan_approval_limit', 15, 2)->nullable()->after('role');
        });

        // Links a customer record to its portal login user for ownership scoping.
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('staff_id')->constrained('users')->nullOnDelete();
        });

        // Race-safe human numbers (loan_number, customer_code, staff_code, receipts).
        // Consumed inside the caller's DB::transaction via SequenceService.
        Schema::create('sequences', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->unsignedBigInteger('value')->default(0);
        });

        DB::table('sequences')->insert([
            ['key' => 'loan_number',   'value' => (int) DB::table('loans')->max('id') + 1000],
            ['key' => 'customer_code', 'value' => (int) DB::table('customers')->max('id') + 1000],
            ['key' => 'staff_code',    'value' => (int) DB::table('users')->max('id')],
            ['key' => 'savings_account','value' => (int) DB::table('savings_accounts')->max('id') + 1000],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');

        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('loan_approval_limit');
        });

        // NOTE: role check is not narrowed back — 'manager' rows may exist.
    }
};
