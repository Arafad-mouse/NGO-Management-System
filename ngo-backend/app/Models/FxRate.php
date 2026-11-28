<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FxRate extends Model
{
    protected $fillable = ['organization_id', 'from_ccy', 'to_ccy', 'rate', 'rate_date', 'source'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'rate_date' => 'date'];
    }
}
