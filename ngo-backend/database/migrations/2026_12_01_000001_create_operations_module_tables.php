<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financing_contracts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_application_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained('loans')->nullOnDelete();
            $table->string('reference', 32);
            $table->string('product', 30)->index();
            $table->string('status', 40)->default('pending_disbursement')->index();
            $table->json('contract_terms')->nullable();
            $table->decimal('principal_amount', 15, 2);
            $table->decimal('profit_amount', 15, 2)->default(0.00);
            $table->decimal('total_payable_amount', 15, 2);
            $table->char('currency_code', 3);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'branch_id', 'status']);
            $table->index(['organization_id', 'customer_id']);
        });

        Schema::create('disbursements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_contract_id')->unique()->constrained()->restrictOnDelete();
            $table->string('disbursement_number', 32);
            $table->decimal('amount', 15, 2);
            $table->char('currency_code', 3);
            $table->string('status', 30)->default('pending_verification')->index();
            $table->string('payment_channel', 30)->default('cash');
            $table->string('payment_reference', 100)->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('authorized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'disbursement_number']);
            $table->index(['organization_id', 'branch_id', 'status']);
        });

        Schema::create('recovery_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_installment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 30);
            $table->text('notes')->nullable();
            $table->decimal('promised_amount', 15, 2)->nullable();
            $table->date('promised_date')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->foreignId('assigned_officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('follow_up_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'loan_id']);
            $table->index(['organization_id', 'status', 'follow_up_at']);
        });

        Schema::table('loans', function (Blueprint $table): void {
            $table->foreignId('financing_contract_id')->nullable()->after('purpose')->constrained()->nullOnDelete();
            $table->string('product', 30)->nullable()->after('financing_contract_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('financing_contract_id');
            $table->dropIndex(['product']);
            $table->dropColumn(['financing_contract_id', 'product']);
        });
        Schema::dropIfExists('recovery_activities');
        Schema::dropIfExists('disbursements');
        Schema::dropIfExists('financing_contracts');
    }
};
