<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToOrganization
{
    protected static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope('organization', function (Builder $query): void {
            $organizationId = app(OrganizationContext::class)->id();
            if ($organizationId !== null) {
                $query->where($query->getModel()->qualifyColumn('organization_id'), $organizationId);
            }
        });

        static::creating(function (Model $model): void {
            $organizationId = app(OrganizationContext::class)->id()
                ?? Organization::where('is_legacy', true)->value('id');

            if ($organizationId && ! $model->getAttribute('organization_id')) {
                $model->setAttribute('organization_id', $organizationId);
            }
        });
    }
}
