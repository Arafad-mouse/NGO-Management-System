<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\OrganizationMembership;

class OrganizationContext
{
    private ?Organization $organization = null;

    private ?OrganizationMembership $membership = null;

    public function set(Organization $organization, OrganizationMembership $membership): void
    {
        $this->organization = $organization;
        $this->membership = $membership;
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
