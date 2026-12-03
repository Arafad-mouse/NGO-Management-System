<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    use BelongsToOrganization;

    protected $fillable = [
        'organization_id', 'from_ccy', 'to_ccy', 'rate', 'rate_date', 'source',
    ];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'rate_date' => 'date'];
    }
}
