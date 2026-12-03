<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\CustomerRegistrationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerRegistration extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<CustomerRegistrationFactory> */
    use HasFactory;

    protected $fillable = [
        'registration_code',
        'branch_id',
        'staff_id',
        'customer_id',
        'reviewed_by',
        'status',
        'payload',
        'documents',
        'review_notes',
        'submitted_at',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'documents' => 'encrypted:array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function guarantors(): HasMany
    {
        return $this->hasMany(CustomerRegistrationGuarantor::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(CustomerRegistrationReview::class)->latest('reviewed_at');
    }
}
