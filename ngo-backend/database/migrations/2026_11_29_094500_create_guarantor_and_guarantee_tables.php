<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guarantors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('reference', 32);
            $table->string('full_name', 150);
            $table->string('phone', 30);
            $table->string('alternate_phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('status', 40)->default('draft')->index();
            $table->longText('payload')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'branch_id', 'status']);
            $table->index(['organization_id', 'phone']);
        });

        Schema::create('guarantor_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('document_type', 60);
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedInteger('file_size');
            $table->string('storage_disk', 60);
            $table->string('storage_path', 500);
            $table->string('status', 32)->default('pending_review')->index();
            $table->timestamps();
            $table->index(['organization_id', 'guarantor_id']);
        });

        Schema::create('guarantor_assessments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->char('currency_code', 3);
            $table->longText('payload');
            $table->string('status', 32)->default('pending_review')->index();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'guarantor_id', 'version']);
            $table->index(['organization_id', 'guarantor_id', 'status']);
        });

        Schema::create('guarantees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->string('reference', 32);
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('contract_type', 40);
            $table->string('contract_id', 80);
            $table->string('relationship', 100);
            $table->decimal('proposed_amount', 15, 2);
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->char('currency_code', 3);
            $table->date('start_date');
            $table->date('expiry_date')->nullable();
            $table->text('conditions')->nullable();
            $table->string('status', 32)->default('pending_approval')->index();
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proposed_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'guarantor_id', 'status']);
            $table->index(['organization_id', 'branch_id', 'status']);
            $table->index(['organization_id', 'contract_type', 'contract_id']);
        });

        Schema::create('guarantor_consents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantee_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('consent_type', 40);
            $table->string('terms_version', 100);
            $table->string('method', 24);
            $table->string('consented_name', 150);
            $table->decimal('coverage_amount', 15, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->string('contract_type', 40)->nullable();
            $table->string('contract_id', 80)->nullable();
            $table->longText('conditions_snapshot')->nullable();
            $table->string('evidence_path', 500)->nullable();
            $table->foreignId('captured_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('consented_at');
            $table->timestamps();
            $table->index(['organization_id', 'guarantor_id', 'consent_type']);
        });

        Schema::create('guarantee_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantee_id')->constrained()->restrictOnDelete();
            $table->string('decision', 24);
            $table->decimal('approved_amount', 15, 2)->nullable();
            $table->text('conditions')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->index(['organization_id', 'guarantee_id', 'decided_at']);
        });

        Schema::create('guarantee_releases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantee_id')->unique()->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->string('evidence_path', 500);
            $table->foreignId('released_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at');
            $table->timestamps();
        });

        Schema::create('guarantee_disputes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantee_id')->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->foreignId('raised_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('raised_at');
            $table->timestamps();
            $table->index(['organization_id', 'guarantee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guarantee_disputes');
        Schema::dropIfExists('guarantee_releases');
        Schema::dropIfExists('guarantee_approvals');
        Schema::dropIfExists('guarantor_consents');
        Schema::dropIfExists('guarantees');
        Schema::dropIfExists('guarantor_assessments');
        Schema::dropIfExists('guarantor_documents');
        Schema::dropIfExists('guarantors');
    }
};
