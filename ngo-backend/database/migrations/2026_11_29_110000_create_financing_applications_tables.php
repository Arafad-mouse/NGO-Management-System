<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financing_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('reference', 32);
            $table->string('product', 30)->index();
            $table->string('customer_type', 30);
            $table->decimal('requested_amount', 15, 2);
            $table->char('currency_code', 3);
            $table->json('product_payload')->nullable();
            $table->json('assessment')->nullable();
            $table->string('status', 40)->default('draft')->index();
            $table->foreignId('assigned_officer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'branch_id', 'status']);
            $table->index(['organization_id', 'customer_id']);
            $table->index(['organization_id', 'product', 'status']);
        });

        Schema::create('financing_application_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_application_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('document_type', 60);
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedInteger('file_size');
            $table->string('storage_disk', 60);
            $table->string('storage_path', 500);
            $table->timestamps();
            $table->index(['organization_id', 'financing_application_id']);
        });

        Schema::create('financing_application_guarantors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_application_id')->constrained()->restrictOnDelete();
            $table->foreignId('guarantor_id')->constrained()->restrictOnDelete();
            $table->string('status', 30)->default('pending_review')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->unique(['financing_application_id', 'guarantor_id']);
            $table->index(['organization_id', 'guarantor_id']);
        });

        Schema::create('financing_application_collaterals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_application_id')->constrained()->restrictOnDelete();
            $table->foreignId('collateral_asset_id')->constrained('collateral_assets')->restrictOnDelete();
            $table->string('status', 30)->default('pending_review')->index();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->unique(['financing_application_id', 'collateral_asset_id']);
            $table->index(['organization_id', 'collateral_asset_id']);
        });

        Schema::create('financing_application_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('financing_application_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('action', 40);
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40)->nullable();
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'financing_application_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financing_application_decisions');
        Schema::dropIfExists('financing_application_collaterals');
        Schema::dropIfExists('financing_application_guarantors');
        Schema::dropIfExists('financing_application_documents');
        Schema::dropIfExists('financing_applications');
    }
};
