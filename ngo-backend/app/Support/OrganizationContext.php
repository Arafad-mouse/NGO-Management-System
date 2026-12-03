<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use Illuminate\Support\Facades\DB;

class OrganizationContext
{
    private ?Organization $organization = null;

    private ?OrganizationMembership $membership = null;

    public function set(Organization $organization, OrganizationMembership $membership): void
    {
        $this->organization = $organization;
        $this->membership = $membership;

        // Session-level tenant context for RLS reads outside transactions;
        // transaction-local context is re-applied by the TransactionBeginning listener.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT set_config(\'app.tenant_id\', ?, false)', [(string) $organization->id]);
        }
    }

    public function id(): ?int
    {
        return $this->organization?->id;
    }

    public function membership(): ?OrganizationMembership
    {
        return $this->membership;
    }
}
