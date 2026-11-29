<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('clerk_organization_id')->nullable()->unique();
            $table->string('name', 150);
            $table->string('legal_name', 150)->nullable();
            $table->string('organization_type', 60)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('primary_currency', 3)->nullable();
            $table->json('supported_currencies')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('preferred_language', 8)->default('en');
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('registration_number', 100)->nullable();
            $table->text('address')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('status', 24)->default('active')->index();
            $table->string('onboarding_status', 24)->default('incomplete')->index();
            $table->json('settings')->nullable();
            $table->boolean('is_legacy')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }
};
