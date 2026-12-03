<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $membership = $this->currentOrganizationMembership();

        return [
            'id' => $this->id,
            'staffCode' => $this->staff_code,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'role' => $this->role,
            'branchId' => $this->branch_id,
            'branchName' => $membership?->relationLoaded('branch') ? $membership->branch?->name : null,
            'status' => $this->status === 'inactive' || ($membership && $membership->status !== 'active')
                ? 'inactive'
                : 'active',
            'memberCount' => $this->assignedCustomers()->count(),
            'joinedAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
