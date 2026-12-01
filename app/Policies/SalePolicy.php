<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Sale;
use App\Models\User;

class SalePolicy
{
    /** Propriétaire : toute sa boutique. Employé : uniquement s'il a le droit de consulter ses ventes. */
    public function viewAny(User $user): bool
    {
        return $user->isOwner() || ($user->isEmployee() && $user->hasPermission(Permission::SalesView));
    }

    public function view(User $user, Sale $sale): bool
    {
        if ($user->shop_id !== $sale->shop_id) {
            return false;
        }

        return $user->isOwner() || ($sale->user_id === $user->id && $user->hasPermission(Permission::SalesView));
    }
}
