<?php

namespace Tests\Feature;

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->shop = $this->shop();
    }

    public function test_employee_without_sales_create_cannot_record_a_sale(): void
    {
        $emp = $this->employee($this->shop, [Permission::ProductsView]);
        $p = $this->product($this->shop);
        $this->actAs($emp)->postJson('/api/v1/sales', ['product_id' => $p->id, 'amount' => 500])->assertStatus(403);
    }

    public function test_employee_without_transfers_create_cannot_record_a_transfer(): void
    {
        $emp = $this->employee($this->shop, [Permission::SalesCreate]);
        $this->actAs($emp)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => '90123456', 'amount' => 100])->assertStatus(403);
    }

    public function test_employee_cannot_cancel_own_sale_without_edit_permission(): void
    {
        $emp = $this->employee($this->shop, [Permission::SalesCreate, Permission::SalesView]);
        $p = $this->product($this->shop);
        $id = $this->uuid();
        $this->actAs($emp)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $p->id, 'amount' => 500])->assertCreated();
        $this->actAs($emp)->postJson("/api/v1/sales/$id/cancel")->assertStatus(403);
    }

    public function test_employee_can_cancel_own_sale_with_permission_but_not_a_colleagues(): void
    {
        $perms = [Permission::SalesCreate, Permission::SalesView, Permission::SalesEdit];
        $e1 = $this->employee($this->shop, $perms);
        $e2 = $this->employee($this->shop, $perms);
        $p = $this->product($this->shop);
        $id = $this->uuid();
        $this->actAs($e1)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $p->id, 'amount' => 500])->assertCreated();
        $this->actAs($e2)->postJson("/api/v1/sales/$id/cancel")->assertStatus(403);
        $this->actAs($e1)->postJson("/api/v1/sales/$id/cancel", ['reason' => 'erreur'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_employee_only_sees_own_sales_even_with_view_permission(): void
    {
        $perms = [Permission::SalesCreate, Permission::SalesView];
        $e1 = $this->employee($this->shop, $perms);
        $e2 = $this->employee($this->shop, $perms);
        $p = $this->product($this->shop);
        $this->actAs($e1)->postJson('/api/v1/sales', ['product_id' => $p->id, 'amount' => 500])->assertCreated();
        $this->actAs($e2)->getJson('/api/v1/sales')->assertOk()->assertJsonCount(0, 'data');
        // Le paramètre user_id est ignoré pour un employé.
        $this->actAs($e2)->getJson('/api/v1/sales?user_id='.$e1->id)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_employee_without_view_permission_cannot_list_sales_or_reports(): void
    {
        $emp = $this->employee($this->shop, [Permission::SalesCreate]);
        $this->actAs($emp)->getJson('/api/v1/sales')->assertStatus(403);
        $this->actAs($emp)->getJson('/api/v1/reports?from='.$this->today().'&to='.$this->today())->assertStatus(403);
    }

    public function test_employee_cannot_manage_employees_or_shop_or_products_without_right(): void
    {
        $emp = $this->employee($this->shop);
        $other = $this->employee($this->shop);
        $this->actAs($emp)->getJson('/api/v1/employees')->assertStatus(403);
        $this->actAs($emp)->putJson("/api/v1/employees/{$other->id}/permissions", ['permissions' => ['products.manage']])->assertStatus(403);
        $this->actAs($emp)->patchJson('/api/v1/shop', ['name' => 'Piraté'])->assertStatus(403);
        $this->actAs($emp)->postJson('/api/v1/products', ['name' => 'X', 'unit_price' => 10])->assertStatus(403);
    }

    public function test_employee_cannot_grant_himself_rights_or_close_the_shop(): void
    {
        $emp = $this->employee($this->shop);
        $this->actAs($emp)->putJson("/api/v1/employees/{$emp->id}/permissions", ['permissions' => Permission::values()])->assertStatus(403);
        $this->actAs($emp)->postJson('/api/v1/closures/shop', ['date' => $this->today(), 'confirmed' => true])->assertStatus(403);
        $this->assertNotContains('products.manage', $emp->refresh()->permissionList());
    }

    public function test_unknown_permission_is_rejected(): void
    {
        $owner = $this->owner($this->shop);
        $emp = $this->employee($this->shop);
        $this->actAs($owner)->putJson("/api/v1/employees/{$emp->id}/permissions", ['permissions' => ['admin.everything']])->assertStatus(422);
    }

    public function test_owner_creating_an_employee_cannot_set_a_role(): void
    {
        $owner = $this->owner($this->shop);
        $r = $this->actAs($owner)->postJson('/api/v1/employees', ['name' => 'Nouveau', 'phone' => '90555555', 'role' => 'owner', 'shop_id' => $this->shop()->id])->assertCreated();
        $this->assertSame('employee', $r->json('data.role'));
        $this->assertSame($this->shop->id, $r->json('data.shop_id'));
        $this->assertNotEmpty($r->json('temporary_password'));
    }

    public function test_deactivating_an_employee_keeps_history_and_cuts_access(): void
    {
        $owner = $this->owner($this->shop);
        $emp = $this->employee($this->shop);
        $p = $this->product($this->shop);
        $this->actAs($emp)->postJson('/api/v1/sales', ['product_id' => $p->id, 'amount' => 500])->assertCreated();
        $this->actAs($owner)->postJson("/api/v1/employees/{$emp->id}/deactivate")->assertOk();
        $this->actAs($emp->refresh())->getJson('/api/v1/products')->assertStatus(403);
        $this->actAs($owner)->getJson('/api/v1/sales')->assertJsonCount(1, 'data');
    }

    public function test_superadmin_cannot_reach_shop_data(): void
    {
        $admin = $this->superadmin();
        $this->actAs($admin, ['admin'])->getJson('/api/v1/sales')->assertStatus(403);
        $this->actAs($admin, ['admin'])->getJson('/api/v1/transfers')->assertStatus(403);
        $this->actAs($admin, ['admin'])->getJson('/api/v1/products')->assertStatus(403);
    }

    public function test_shop_users_cannot_reach_admin_routes(): void
    {
        $owner = $this->owner($this->shop);
        $this->actAs($owner)->getJson('/api/v1/admin/overview')->assertStatus(403);
        $this->actAs($owner, ['admin'])->getJson('/api/v1/admin/overview')->assertStatus(403);   // rôle insuffisant même avec une capacité forgée
    }
}
