<?php

namespace App\Models\Concerns;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A model of one condominium (#45). While a panel request has a
 * condominium in the TenantContext, every query is limited to it (so the
 * route binding of another condominium's record answers 404) and a new
 * record gets it when none is given.
 *
 * With no context (bot, queue, console) nothing is filtered. A query that
 * must see other condominiums inside a panel request uses
 * withoutGlobalScope(BelongsToCondominium::SCOPE).
 */
trait BelongsToCondominium
{
    public const SCOPE = 'condominium';

    protected static function bootBelongsToCondominium(): void
    {
        static::addGlobalScope(self::SCOPE, function (Builder $query) {
            if ($condominiumId = app(TenantContext::class)->condominiumId()) {
                $query->where($query->qualifyColumn('condominium_id'), $condominiumId);
            }
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('condominium_id') === null) {
                $model->setAttribute('condominium_id', app(TenantContext::class)->condominiumId());
            }
        });
    }
}
