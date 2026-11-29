<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('nid', 30)->nullable()->change();
            $table->enum('kyc_status', ['pending_verification', 'verified', 'rejected', 'requires_additional_information'])
                ->default('verified')
                ->after('status')
                ->index();
            $table->enum('customer_type', ['individual', 'group', 'business'])->default('individual')->after('kyc_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['kyc_status', 'customer_type']);
        });
    }
};
