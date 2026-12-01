<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    /** Lire le catalogue : nécessaire pour vendre, donc accordé aussi à ceux qui peuvent saisir des ventes. */
    public function viewAny(User $user): bool
    {
        return $user->isOwner() || ($user->isEmployee() && (
            $user->hasPermission(Permission::ProductsView)
            || $user->hasPermission(Permission::ProductsManage)
            || $user->hasPermission(Permission::SalesCreate)
        ));
    }

    public function view(User $user, Product $product): bool
    {
        return $user->shop_id === $product->shop_id && $this->viewAny($user);
    }
}
