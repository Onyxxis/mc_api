<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

/** Une boutique ne doit jamais voir ni modifier les données d'une autre, même en manipulant les identifiants. */
class ShopIsolationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private $a;
    private $b;
    private $ownerA;
    private $ownerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->a = $this->shop('A');
        $this->b = $this->shop('B');
        $this->ownerA = $this->owner($this->a);
        $this->ownerB = $this->owner($this->b);
    }

    private function saleOfB(): string
    {
        $p = $this->product($this->b, 'Produit B');
        $id = $this->uuid();
        $this->actAs($this->ownerB)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $p->id, 'amount' => 1000])->assertCreated();

        return $id;
    }

    public function test_cannot_read_update_or_cancel_a_sale_of_another_shop(): void
    {
        $id = $this->saleOfB();
        $this->actAs($this->ownerA)->getJson("/api/v1/sales/$id")->assertNotFound();
        $this->actAs($this->ownerA)->patchJson("/api/v1/sales/$id", ['amount' => 5])->assertNotFound();
        $this->actAs($this->ownerA)->postJson("/api/v1/sales/$id/cancel")->assertNotFound();
        $this->assertSame('valid', Sale::query()->withoutGlobalScopes()->find($id)->status);
    }

    public function test_lists_only_contain_own_shop_data(): void
    {
        $this->saleOfB();
        $this->actAs($this->ownerA)->getJson('/api/v1/sales')->assertOk()->assertJsonCount(0, 'data');
        $this->actAs($this->ownerB)->getJson('/api/v1/sales')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_cannot_sell_a_product_of_another_shop(): void
    {
        $productB = $this->product($this->b);
        $this->actAs($this->ownerA)->postJson('/api/v1/sales', ['product_id' => $productB->id, 'amount' => 500])->assertNotFound();
    }

    public function test_shop_id_sent_by_the_client_is_ignored(): void
    {
        $p = $this->product($this->a);
        $id = $this->uuid();
        $this->actAs($this->ownerA)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $p->id, 'amount' => 500, 'shop_id' => $this->b->id, 'user_id' => $this->ownerB->id])->assertCreated();
        $sale = Sale::query()->withoutGlobalScopes()->find($id);
        $this->assertSame($this->a->id, $sale->shop_id);
        $this->assertSame($this->ownerA->id, $sale->user_id);
    }

    public function test_cannot_access_products_employees_or_transfers_of_another_shop(): void
    {
        $pB = $this->product($this->b);
        $eB = $this->employee($this->b);
        $this->actAs($this->ownerA)->getJson("/api/v1/products/{$pB->id}")->assertNotFound();
        $this->actAs($this->ownerA)->patchJson("/api/v1/products/{$pB->id}", ['name' => 'Piraté'])->assertNotFound();
        $this->actAs($this->ownerA)->getJson("/api/v1/employees/{$eB->id}")->assertNotFound();
        $this->actAs($this->ownerA)->postJson("/api/v1/employees/{$eB->id}/deactivate")->assertNotFound();
        $this->actAs($this->ownerA)->putJson("/api/v1/employees/{$eB->id}/permissions", ['permissions' => ['products.manage']])->assertNotFound();

        $tid = $this->uuid();
        $this->actAs($this->ownerB)->postJson('/api/v1/transfers', ['id' => $tid, 'type_code' => 'send', 'beneficiary_phone' => '90123456', 'amount' => 1000])->assertCreated();
        $this->actAs($this->ownerA)->getJson("/api/v1/transfers/$tid")->assertNotFound();
        $this->actAs($this->ownerA)->postJson("/api/v1/transfers/$tid/cancel")->assertNotFound();
    }

    public function test_reusing_an_identifier_of_another_shop_does_not_overwrite_or_leak(): void
    {
        $id = $this->saleOfB();
        $pA = $this->product($this->a);
        $this->actAs($this->ownerA)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $pA->id, 'amount' => 1])->assertStatus(409);
        $this->assertSame($this->b->id, Sale::query()->withoutGlobalScopes()->find($id)->shop_id);
    }

    public function test_closure_of_shop_a_does_not_lock_shop_b(): void
    {
        $this->actAs($this->ownerA)->postJson('/api/v1/closures/shop', ['date' => $this->today(), 'confirmed' => true])->assertCreated();
        $pB = $this->product($this->b);
        $this->actAs($this->ownerB)->postJson('/api/v1/sales', ['product_id' => $pB->id, 'amount' => 500])->assertCreated();
    }

    public function test_application_layer_refuses_a_cross_shop_write(): void
    {
        $this->actAs($this->ownerA)->getJson('/api/v1/products')->assertOk();   // pose le contexte de la boutique A
        app(\App\Support\TenantContext::class)->set($this->a->id);
        $this->expectException(\LogicException::class);
        $p = new \App\Models\Product();
        $p->forceFill(['shop_id' => $this->b->id, 'name' => 'x', 'unit_price' => 1])->save();
    }
}
