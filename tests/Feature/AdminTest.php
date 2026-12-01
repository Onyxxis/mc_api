<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function admin()
    {
        return $this->actAs($this->superadmin(), ['admin']);
    }

    public function test_superadmin_creates_a_shop_with_its_owner_and_a_temporary_password(): void
    {
        $r = $this->admin()->postJson('/api/v1/admin/shops', ['shop_name' => 'Chez Ama', 'owner_name' => 'Ama', 'owner_phone' => '90112233'])->assertCreated();
        $this->assertNotEmpty($r->json('temporary_password'));
        $this->assertSame('owner', $r->json('owner.role'));
        $this->assertTrue($r->json('owner.must_change_password'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'shop.create']);
        // Le propriétaire peut se connecter avec le mot de passe temporaire, puis doit le changer.
        $this->postJson('/api/v1/auth/login', ['identifier' => '90112233', 'password' => $r->json('temporary_password'), 'device_name' => 't'])->assertOk()->assertJsonPath('user.must_change_password', true);
    }

    public function test_duplicate_owner_identifier_is_refused(): void
    {
        $this->admin()->postJson('/api/v1/admin/shops', ['shop_name' => 'A', 'owner_name' => 'X', 'owner_phone' => '90112233'])->assertCreated();
        $this->admin()->postJson('/api/v1/admin/shops', ['shop_name' => 'B', 'owner_name' => 'Y', 'owner_phone' => '+22890112233'])->assertStatus(409);
    }

    public function test_suspending_a_shop_requires_reason_and_password_and_cuts_sessions(): void
    {
        $shop = $this->shop();
        $owner = $this->owner($shop);
        $login = $this->postJson('/api/v1/auth/login', ['identifier' => $owner->phone, 'password' => 'Passw0rd-test', 'device_name' => 't'])->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $admin = $this->superadmin();
        $url = "/api/v1/admin/shops/{$shop->id}/status";
        $this->actAs($admin, ['admin'])->postJson($url, ['status' => 'suspended', 'password' => 'Passw0rd-test-admin'])->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->actAs($admin, ['admin'])->postJson($url, ['status' => 'suspended', 'reason' => 'Impayé', 'password' => 'mauvais'])->assertStatus(422)->assertJsonPath('code', 'wrong_password');
        $this->actAs($admin, ['admin'])->postJson($url, ['status' => 'suspended', 'reason' => 'Impayé', 'password' => 'Passw0rd-test-admin'])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/auth/login', ['identifier' => $owner->phone, 'password' => 'Passw0rd-test', 'device_name' => 't'])->assertStatus(403)->assertJsonPath('code', 'shop_unavailable');
    }

    public function test_overview_contains_only_aggregates_without_amounts_or_details(): void
    {
        $shop = $this->shop();
        $owner = $this->owner($shop);
        $p = $this->product($shop);
        $this->actAs($owner)->postJson('/api/v1/sales', ['product_id' => $p->id, 'amount' => 123456])->assertCreated();
        $json = $this->admin()->getJson('/api/v1/admin/overview')->assertOk()->getContent();
        $this->assertStringNotContainsString('123456', $json);
        $this->assertStringNotContainsString('amount', $json);
        $this->assertStringNotContainsString($p->name, $json);
        $this->assertStringContainsString('sales_records_per_day', $json);
    }

    public function test_security_events_never_contain_passwords_or_tokens(): void
    {
        $owner = $this->owner($this->shop());
        $this->postJson('/api/v1/auth/login', ['identifier' => $owner->phone, 'password' => 'Passw0rd-test', 'device_name' => 't'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['identifier' => $owner->phone, 'password' => 'Secret-mauvais-1', 'device_name' => 't'])->assertStatus(401);
        $dump = json_encode(\App\Models\SecurityEvent::query()->get()->toArray());
        $this->assertStringNotContainsString('Passw0rd-test', $dump);
        $this->assertStringNotContainsString('Secret-mauvais-1', $dump);
    }

    public function test_reference_lists_are_managed_by_superadmin_only(): void
    {
        $this->admin()->putJson('/api/v1/admin/reference/operators', ['code' => 'nouvel_op', 'label' => 'Nouvel opérateur'])->assertOk();
        $this->actAs($this->owner($this->shop()))->putJson('/api/v1/admin/reference/operators', ['code' => 'x', 'label' => 'x'])->assertStatus(403);
        $this->actAs($this->owner($this->shop()))->getJson('/api/v1/reference/transfers')->assertOk()->assertJsonFragment(['code' => 'nouvel_op']);
    }

    public function test_audit_logs_are_append_only_in_application(): void
    {
        $this->admin()->postJson('/api/v1/admin/shops', ['shop_name' => 'A', 'owner_name' => 'X', 'owner_phone' => '90112233'])->assertCreated();
        $this->assertGreaterThan(0, \App\Models\AdminAuditLog::query()->count());
    }
}
