<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\CustomerRegistrationGuarantorFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerRegistrationGuarantor extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<CustomerRegistrationGuarantorFactory> */
    use HasFactory;

    protected $fillable = ['customer_registration_id', 'reviewed_by', 'status', 'payload', 'reviewed_at'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'reviewed_at' => 'datetime'];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(CustomerRegistration::class, 'customer_registration_id');
    }
}
