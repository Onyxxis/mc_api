<?php

namespace Tests\Support;

use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\ShopStatus;
use App\Models\EmployeePermission;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Laravel\Sanctum\Sanctum;

trait BuildsTenants
{
    protected function seedReference(): void
    {
        $this->seed(DatabaseSeeder::class);
    }

    protected function shop(string $name = 'Boutique'): Shop
    {
        $s = new Shop();
        $s->forceFill(['name' => $name, 'status' => ShopStatus::Active, 'currency' => 'XOF', 'timezone' => 'Africa/Lome'])->save();

        return $s;
    }

    private int $seq = 0;

    protected function owner(Shop $shop): User
    {
        $u = new User();
        $u->forceFill([
            'shop_id' => $shop->id, 'role' => Role::Owner, 'name' => 'Owner '.++$this->seq,
            'phone' => '+2289000'.str_pad((string) (1000 + $this->seq), 4, '0', STR_PAD_LEFT), 'password' => 'Passw0rd-test', 'is_active' => true,
        ])->save();

        return $u;
    }

    /** @param list<Permission> $permissions */
    protected function employee(Shop $shop, ?array $permissions = null): User
    {
        $u = new User();
        $u->forceFill([
            'shop_id' => $shop->id, 'role' => Role::Employee, 'name' => 'Employee '.++$this->seq,
            'phone' => '+2289100'.str_pad((string) (1000 + $this->seq), 4, '0', STR_PAD_LEFT), 'password' => 'Passw0rd-test', 'is_active' => true,
        ])->save();
        foreach ($permissions ?? Permission::defaults() as $p) {
            EmployeePermission::query()->forceCreate(['user_id' => $u->id, 'permission' => $p->value]);
        }

        return $u->refresh();
    }

    protected function superadmin(bool $mfa = true): User
    {
        $u = new User();
        $u->forceFill([
            'role' => Role::Superadmin, 'name' => 'Admin', 'email' => 'admin'.++$this->seq.'@example.com',
            'password' => 'Passw0rd-test-admin', 'is_active' => true, 'mfa_enabled' => $mfa,
        ])->save();

        return $u;
    }

    protected function product(Shop $shop, string $name = 'Eau', string $price = '500'): Product
    {
        $p = new Product();
        $p->forceFill(['shop_id' => $shop->id, 'name' => $name, 'unit_price' => $price, 'is_active' => true])->save();

        return $p;
    }

    protected function actAs(User $user, array $abilities = ['shop']): static
    {
        Sanctum::actingAs($user, $abilities);

        return $this;
    }

    protected function today(): string
    {
        return CarbonImmutable::now('Africa/Lome')->toDateString();
    }

    protected function uuid(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }
}
