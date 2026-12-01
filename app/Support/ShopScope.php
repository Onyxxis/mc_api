<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Filtre automatique : toute requête sur un modèle « de boutique » est limitée à la boutique courante. */
final class ShopScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $shopId = app(TenantContext::class)->shopId();
        if ($shopId !== null) {
            $builder->where($model->getTable().'.shop_id', $shopId);
        }
    }
}
