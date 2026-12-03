<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collateral_assets', function (Blueprint $table): void {
            // none = declared unencumbered, disclosed = unresolved lien (blocks release),
            // discharged = lien existed but was formally released.
            $table->string('lien_status', 20)->default('none')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('collateral_assets', function (Blueprint $table): void {
            $table->dropColumn('lien_status');
        });
    }
};
