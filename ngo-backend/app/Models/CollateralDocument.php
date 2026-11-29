<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CollateralDocument extends Model
{
    use BelongsToOrganization;
    use HasFactory;

    protected $fillable = [
        'organization_id', 'branch_id', 'collateral_asset_id', 'uploaded_by',
        'document_type', 'original_name', 'mime_type', 'file_size',
        'storage_disk', 'storage_path',
    ];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(CollateralAsset::class, 'collateral_asset_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
