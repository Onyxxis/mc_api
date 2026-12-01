<?php

namespace Tests\Feature;

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class ClosureTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private $shop;
    private $owner;
    private $emp;
    private $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->shop = $this->shop();
        $this->owner = $this->owner($this->shop);
        $this->emp = $this->employee($this->shop, [Permission::SalesCreate, Permission::TransfersCreate, Permission::SalesView, Permission::SalesEdit, Permission::TransfersEdit]);
        $this->product = $this->product($this->shop);
    }

    private function sell($user, int $amount = 500)
    {
        return $this->actAs($user)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => $amount]);
    }

    private function closeEmployee($user)
    {
        return $this->actAs($user)->postJson('/api/v1/closures/employee', ['date' => $this->today(), 'confirmed' => true]);
    }

    public function test_individual_closure_locks_only_that_employee(): void
    {
        $other = $this->employee($this->shop);
        $this->sell($this->emp)->assertCreated();
        $this->closeEmployee($this->emp)->assertCreated();
        $this->sell($this->emp)->assertStatus(423)->assertJsonPath('code', 'day_locked');
        $this->sell($other)->assertCreated();          // un collègue peut continuer
        $this->sell($this->owner)->assertCreated();    // le propriétaire aussi
    }

    public function test_closed_employee_cannot_edit_cancel_or_record_transfers(): void
    {
        $id = $this->uuid();
        $this->actAs($this->emp)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $this->product->id, 'amount' => 500])->assertCreated();
        $this->closeEmployee($this->emp)->assertCreated();
        $this->actAs($this->emp)->patchJson("/api/v1/sales/$id", ['amount' => 900])->assertStatus(423);
        $this->actAs($this->emp)->postJson("/api/v1/sales/$id/cancel")->assertStatus(423);
        $this->actAs($this->emp)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => '90123456', 'amount' => 100])->assertStatus(423);
    }

    public function test_employee_cannot_reopen_his_own_closure_or_close_twice(): void
    {
        $this->closeEmployee($this->emp)->assertCreated();
        $this->closeEmployee($this->emp)->assertStatus(409)->assertJsonPath('code', 'already_closed');
        $this->actAs($this->emp)->postJson('/api/v1/closures/shop/reopen', ['date' => $this->today(), 'confirmed' => true])->assertStatus(403);
        $this->actAs($this->emp)->postJson('/api/v1/closures/employee/reopen', ['date' => $this->today(), 'user_id' => $this->emp->id, 'confirmed' => true])->assertStatus(403);
    }

    public function test_owner_can_reopen_an_individual_closure(): void
    {
        $this->closeEmployee($this->emp)->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/closures/employee/reopen', ['date' => $this->today(), 'user_id' => $this->emp->id, 'confirmed' => true])->assertOk();
        $this->sell($this->emp)->assertCreated();
    }

    public function test_general_closure_locks_everyone_and_only_the_owner_can_do_it(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/closures/shop', ['date' => $this->today(), 'confirmed' => true])->assertCreated();
        $this->sell($this->emp)->assertStatus(423);
        $this->sell($this->owner)->assertStatus(423);
    }

    public function test_reopening_the_day_unlocks_everyone_and_keeps_history(): void
    {
        $this->closeEmployee($this->emp)->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/closures/shop', ['date' => $this->today(), 'confirmed' => true])->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/closures/shop/reopen', ['date' => $this->today(), 'confirmed' => true])->assertOk();
        $this->sell($this->emp)->assertCreated();          // la clôture individuelle est rouverte avec la journée
        $actions = collect($this->actAs($this->owner)->getJson('/api/v1/closures/history')->json('data'))->pluck('action')->all();
        $this->assertContains('close', $actions);
        $this->assertContains('reopen', $actions);
    }

    public function test_closure_requires_explicit_confirmation_and_refuses_future_dates(): void
    {
        $this->actAs($this->emp)->postJson('/api/v1/closures/employee', ['date' => $this->today()])->assertStatus(422);
        $this->actAs($this->owner)->postJson('/api/v1/closures/shop', ['date' => now()->addDays(2)->toDateString(), 'confirmed' => true])->assertStatus(422);
    }

    public function test_closure_snapshot_keeps_sales_and_transfers_separate(): void
    {
        $this->sell($this->emp, 2000)->assertCreated();
        $this->actAs($this->emp)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => '90123456', 'amount' => 7000])->assertCreated();
        $recap = $this->actAs($this->emp)->getJson('/api/v1/closures/recap?date='.$this->today())->assertOk()->json('data');
        $this->assertSame('2000.00', $recap['sales']['total']);
        $this->assertSame('7000.00', $recap['transfers']['total']);
        $this->assertArrayNotHasKey('grand_total', $recap);
    }

    public function test_dashboard_never_adds_transfers_to_sales(): void
    {
        $this->sell($this->owner, 2000)->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/transfers', ['type_code' => 'deposit', 'beneficiary_phone' => '90123456', 'amount' => 50000])->assertCreated();
        $d = $this->actAs($this->owner)->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertSame('2000.00', $d['sales']['total']);
        $this->assertSame('50000.00', $d['transfers']['total']);
    }

    public function test_products_without_sales_are_reported_at_closure(): void
    {
        $unsold = $this->product($this->shop, 'Invendu', '100');
        $this->sell($this->emp)->assertCreated();
        $recap = $this->actAs($this->emp)->getJson('/api/v1/closures/recap?date='.$this->today())->json('data');
        $this->assertSame([$unsold->id], array_column($recap['products_without_sales'], 'product_id'));
    }
}
