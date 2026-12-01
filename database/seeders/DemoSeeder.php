<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\ShopStatus;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Models\EmployeePermission;
use Illuminate\Database\Seeder;

/** Données de démonstration, uniquement en environnement local. Mots de passe de démo à ne jamais réutiliser. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (Shop::query()->where('name', 'Boutique Démo')->exists()) {
            return;
        }
        $shop = new Shop();
        $shop->forceFill(['name' => 'Boutique Démo', 'status' => ShopStatus::Active, 'currency' => 'XOF', 'timezone' => 'Africa/Lome'])->save();

        $owner = new User();
        $owner->forceFill(['shop_id' => $shop->id, 'role' => Role::Owner, 'name' => 'Propriétaire Démo', 'phone' => '+22890000001', 'password' => 'Demo-Local-12345', 'is_active' => true])->save();

        $emp = new User();
        $emp->forceFill(['shop_id' => $shop->id, 'role' => Role::Employee, 'name' => 'Employé Démo', 'phone' => '+22890000002', 'password' => 'Demo-Local-12345', 'is_active' => true])->save();
        foreach ([Permission::SalesCreate, Permission::TransfersCreate, Permission::SalesView, Permission::ProductsView] as $p) {
            EmployeePermission::query()->forceCreate(['user_id' => $emp->id, 'permission' => $p->value]);
        }

        foreach ([['Eau minérale', 500], ['Pain', 300], ['Sucre', 1000], ['Huile', 2500], ['Riz', 1800]] as [$name, $price]) {
            $p = new Product();
            $p->forceFill(['shop_id' => $shop->id, 'name' => $name, 'unit_price' => $price, 'is_active' => true])->save();
        }
    }
}
