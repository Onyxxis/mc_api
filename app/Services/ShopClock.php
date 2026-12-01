<?php

namespace App\Services;

use App\Models\Shop;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Date métier d'une boutique, calculée dans son fuseau horaire (jamais celui du serveur ni du téléphone). */
class ShopClock
{
    public function today(Shop $shop): string
    {
        return CarbonImmutable::now($shop->timezone)->toDateString();
    }

    public function businessDate(Shop $shop, CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone($shop->timezone)->toDateString();
    }

    public function isFuture(Shop $shop, string $date): bool
    {
        return $date > $this->today($shop);
    }
}
