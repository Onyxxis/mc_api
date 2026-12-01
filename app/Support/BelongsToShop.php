<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Isolation entre boutiques côté application :
 *  - portée globale sur shop_id ;
 *  - refus de toute écriture dont le shop_id diffère de la boutique courante.
 */
trait BelongsToShop
{
    public static function bootBelongsToShop(): void
    {
        static::addGlobalScope(new ShopScope());

        static::saving(function ($model): void {
            $current = app(TenantContext::class)->shopId();
            if ($current !== null && $model->shop_id !== $current) {
                throw new LogicException('Écriture inter-boutiques refusée.');
            }
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
