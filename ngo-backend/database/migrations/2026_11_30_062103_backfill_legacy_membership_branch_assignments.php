<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $legacyOrganizationId = DB::table('organizations')
            ->where('is_legacy', true)
            ->value('id');

        if (! $legacyOrganizationId) {
            return;
        }

        DB::table('organization_memberships')
            ->join('users', 'users.id', '=', 'organization_memberships.user_id')
            ->where('organization_memberships.organization_id', $legacyOrganizationId)
            ->whereNull('organization_memberships.branch_id')
            ->whereNotNull('users.branch_id')
            ->select('organization_memberships.id as membership_id', 'users.branch_id')
            ->orderBy('organization_memberships.id')
            ->chunkById(500, function (Collection $memberships): void {
                foreach ($memberships as $membership) {
                    DB::table('organization_memberships')
                        ->where('id', $membership->membership_id)
                        ->whereNull('branch_id')
                        ->update(['branch_id' => $membership->branch_id]);
                }
            }, 'organization_memberships.id', 'membership_id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Existing branch assignments remain valid and are intentionally retained.
    }
};
