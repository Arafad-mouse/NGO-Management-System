<?php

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
        Schema::table('clerk_webhook_events', function (Blueprint $table) {
            $table->string('status', 20)->default('pending')->after('event_type');
            $table->unsignedInteger('attempts')->default(0)->after('status');
            $table->string('last_error')->nullable()->after('attempts');
            $table->timestamp('processed_at')->nullable()->change();
        });

        DB::table('clerk_webhook_events')
            ->whereNotNull('processed_at')
            ->update(['status' => 'processed', 'attempts' => 1]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clerk_webhook_events', function (Blueprint $table) {
            $table->dropColumn(['status', 'attempts', 'last_error']);
        });
    }
};
