<?php

namespace App\Models;

use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'branch_id',
        'role',
        'loan_approval_limit',
        'staff_code',
        'status',
        'last_login_at',
        'clerk_user_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function assignedCustomers(): HasMany
    {
        return $this->hasMany(Customer::class, 'staff_id');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class, 'staff_id');
    }

    public function organizationMemberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    public function currentOrganizationMembership(): ?OrganizationMembership
    {
        $context = app(OrganizationContext::class);
        $membership = $context->membership();
        if ($membership && (string) $membership->user_id === (string) $this->getKey()) {
            return $membership;
        }

        $organizationId = $context->id();
        if ($organizationId === null) {
            return null;
        }

        if ($this->relationLoaded('organizationMemberships')) {
            return $this->organizationMemberships->first(
                fn (OrganizationMembership $membership): bool => (int) $membership->organization_id === $organizationId
            );
        }

        return $this->organizationMemberships()
            ->where('organization_id', $organizationId)
            ->first();
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    public function isCustomer(): bool
    {
        return $this->role === 'customer';
    }

    public function getRoleAttribute(mixed $value): mixed
    {
        $role = $this->currentOrganizationMembership()?->application_role;

        return $role === 'owner' ? 'admin' : ($role ?? $value);
    }

    public function getBranchIdAttribute(mixed $value): mixed
    {
        $membership = $this->currentOrganizationMembership();

        return $membership ? $membership->branch_id : $value;
    }
}
