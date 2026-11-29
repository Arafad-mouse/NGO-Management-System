<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use HasFactory;

    protected $fillable = [
        'clerk_organization_id', 'name', 'legal_name', 'organization_type', 'country',
        'primary_currency', 'supported_currencies', 'timezone', 'preferred_language',
        'email', 'phone', 'registration_number', 'address', 'logo_path', 'status',
        'onboarding_status', 'settings', 'is_legacy', 'accounting_status',
    ];

    protected function casts(): array
    {
        return [
            'supported_currencies' => 'array',
            'settings' => 'array',
            'is_legacy' => 'boolean',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }
}
