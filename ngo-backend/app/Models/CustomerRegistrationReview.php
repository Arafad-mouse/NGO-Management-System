<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerRegistrationReview extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'customer_registration_id',
        'from_status',
        'to_status',
        'review_notes',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(CustomerRegistration::class, 'customer_registration_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
