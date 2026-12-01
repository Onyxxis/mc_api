<?php

namespace App\Services;

use App\Exceptions\DomainRuleException;
use App\Models\DayClosure;
use App\Models\User;

/** Point unique de vérification du verrouillage d'une journée. */
class ClosureGuard
{
    /** Une journée est verrouillée pour un auteur si la boutique OU l'employé l'a clôturée (et non rouverte). */
    public function isLocked(string $shopId, string $userId, string $date): bool
    {
        return DayClosure::query()
            ->where('shop_id', $shopId)
            ->whereDate('business_date', $date)
            ->where('status', 'closed')
            ->whereIn('scope_key', ['shop', 'user:'.$userId])
            ->exists();
    }

    public function assertOpen(User|string $author, string $date, ?string $shopId = null): void
    {
        $userId = $author instanceof User ? $author->id : $author;
        $shopId ??= $author instanceof User ? $author->shop_id : null;
        if ($this->isLocked((string) $shopId, $userId, $date)) {
            throw DomainRuleException::locked();
        }
    }
}
