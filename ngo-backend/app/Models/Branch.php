<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'name_bn',
        'address',
        'phone',
        'email',
        'status',
    ];

    public function staffMemberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class, 'branch_id')
            ->where('organization_id', app(OrganizationContext::class)->id())
            ->where('status', 'active')
            ->whereIn('application_role', ['owner', 'admin', 'manager', 'staff']);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'branch_id');
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class, 'branch_id');
    }

    public function savingsAccounts(): HasMany
    {
        return $this->hasMany(SavingsAccount::class, 'branch_id');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class, 'branch_id');
    }
}
