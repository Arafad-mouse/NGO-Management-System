<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GlAccount extends Model
{
    use BelongsToOrganization;

    protected $table = 'chart_of_accounts';

    protected $fillable = [
        'organization_id', 'code', 'name', 'type', 'currency',
        'parent_id', 'is_postable', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_postable' => 'boolean', 'is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(GlAccount::class, 'parent_id');
    }

    public static function byCode(string $code): ?self
    {
        return static::where('code', $code)->first();
    }
}
