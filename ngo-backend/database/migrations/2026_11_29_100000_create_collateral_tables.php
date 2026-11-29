<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collateral_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('reference', 32);
            $table->string('category', 40)->index();
            $table->string('name', 200);
            $table->string('owner_name', 200)->nullable();
            $table->decimal('estimated_value', 15, 2)->nullable();
            $table->decimal('assessed_value', 15, 2)->nullable();
            $table->char('currency_code', 3);
            $table->json('attributes')->nullable();
            $table->string('status', 40)->default('draft')->index();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'reference']);
            $table->index(['organization_id', 'branch_id', 'status']);
            $table->index(['organization_id', 'customer_id']);
        });

        Schema::create('collateral_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('collateral_asset_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('document_type', 60);
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->unsignedInteger('file_size');
            $table->string('storage_disk', 60);
            $table->string('storage_path', 500);
            $table->timestamps();
            $table->index(['organization_id', 'collateral_asset_id']);
        });

        Schema::create('collateral_valuations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('collateral_asset_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->char('currency_code', 3);
            $table->decimal('estimated_value', 15, 2)->nullable();
            $table->decimal('market_value', 15, 2)->nullable();
            $table->decimal('assessed_value', 15, 2)->nullable();
            $table->date('valuation_date');
            $table->string('valuator_name', 150)->nullable();
            $table->string('valuator_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 32)->default('pending_review')->index();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'collateral_asset_id', 'version']);
            $table->index(['organization_id', 'collateral_asset_id', 'status']);
        });

        Schema::create('collateral_pledges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('collateral_asset_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('contract_type', 40)->default('legacy_mfi_loan');
            $table->string('contract_id', 80);
            $table->decimal('financing_amount', 15, 2);
            $table->decimal('collateral_value', 15, 2);
            $table->decimal('ltv_percent', 7, 2)->nullable();
            $table->char('currency_code', 3);
            $table->date('pledged_at');
            $table->string('status', 32)->default('pledged')->index();
            $table->foreignId('pledged_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->string('release_evidence_path', 500)->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'collateral_asset_id', 'status']);
            $table->index(['organization_id', 'loan_id']);
            $table->index(['organization_id', 'customer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collateral_pledges');
        Schema::dropIfExists('collateral_valuations');
        Schema::dropIfExists('collateral_documents');
        Schema::dropIfExists('collateral_assets');
    }
};
