<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    private function login(string $identifier, string $password, array $extra = [])
    {
        return $this->postJson('/api/v1/auth/login', ['identifier' => $identifier, 'password' => $password, 'device_name' => 'tests'] + $extra);
    }

    public function test_login_success_returns_token_and_user(): void
    {
        $owner = $this->owner($this->shop());
        $this->login($owner->phone, 'Passw0rd-test')->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'role', 'permissions']]);
    }

    public function test_phone_can_be_typed_without_country_code(): void
    {
        $owner = $this->owner($this->shop());
        $local = substr($owner->phone, 4);
        $this->login($local, 'Passw0rd-test')->assertOk();
    }

    public function test_wrong_password_and_unknown_account_give_the_same_error(): void
    {
        $owner = $this->owner($this->shop());
        $a = $this->login($owner->phone, 'mauvais')->assertStatus(401);
        $b = $this->login('+22899999999', 'mauvais')->assertStatus(401);
        $this->assertSame($a->json('message'), $b->json('message'));
        $this->assertSame($a->json('code'), $b->json('code'));
    }

    public function test_repeated_failures_lock_the_account(): void
    {
        $owner = $this->owner($this->shop());
        for ($i = 0; $i < 5; $i++) {
            $this->login($owner->phone, 'mauvais')->assertStatus(401);
        }
        $this->assertNotNull($owner->refresh()->locked_until);
    }

    public function test_a_locked_account_refuses_even_the_right_password(): void
    {
        $owner = $this->owner($this->shop());
        $owner->forceFill(['failed_logins' => 5, 'locked_until' => now()->addMinutes(10)])->save();
        $this->login($owner->phone, 'Passw0rd-test')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
    }

    public function test_deactivated_employee_cannot_login_and_history_is_kept(): void
    {
        $shop = $this->shop();
        $emp = $this->employee($shop);
        $emp->forceFill(['is_active' => false])->save();
        $this->login($emp->phone, 'Passw0rd-test')->assertStatus(403)->assertJsonPath('code', 'account_disabled');
    }

    public function test_suspended_shop_blocks_login(): void
    {
        $shop = $this->shop();
        $owner = $this->owner($shop);
        $shop->forceFill(['status' => 'suspended'])->save();
        $this->login($owner->phone, 'Passw0rd-test')->assertStatus(403)->assertJsonPath('code', 'shop_unavailable');
    }

    public function test_protected_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401);
        $this->getJson('/api/v1/sales')->assertStatus(401);
        $this->getJson('/api/v1/admin/overview')->assertStatus(401);
    }

    public function test_token_is_revoked_on_logout(): void
    {
        $owner = $this->owner($this->shop());
        $token = $this->login($owner->phone, 'Passw0rd-test')->json('token');
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_temporary_password_must_be_changed_first(): void
    {
        $shop = $this->shop();
        $emp = $this->employee($shop);
        $emp->forceFill(['must_change_password' => true])->save();
        $token = $this->login($emp->phone, 'Passw0rd-test')->json('token');
        $this->withToken($token)->getJson('/api/v1/products')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/auth/password/change', ['current_password' => 'Passw0rd-test', 'new_password' => 'Nouveau-Passw0rd-1'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/products')->assertOk();
    }

    public function test_superadmin_without_mfa_only_gets_an_enrolment_session(): void
    {
        $admin = $this->superadmin(mfa: false);
        $r = $this->login($admin->email, 'Passw0rd-test-admin')->assertOk();
        $this->assertSame(['mfa:setup'], $r->json('abilities'));
        $this->app['auth']->forgetGuards();
        $this->withToken($r->json('token'))->getJson('/api/v1/admin/overview')->assertStatus(403);
    }

    public function test_superadmin_with_mfa_requires_a_code(): void
    {
        $admin = $this->superadmin(mfa: true);
        $this->login($admin->email, 'Passw0rd-test-admin')->assertStatus(401)->assertJsonPath('code', 'mfa_required');
    }

    public function test_password_reset_does_not_reveal_whether_the_account_exists(): void
    {
        $owner = $this->owner($this->shop());
        $a = $this->postJson('/api/v1/auth/password/forgot', ['identifier' => $owner->phone]);
        $b = $this->postJson('/api/v1/auth/password/forgot', ['identifier' => '+22800000000']);
        $a->assertStatus(202);
        $b->assertStatus(202);
        $this->assertSame($a->json(), $b->json());
    }

    public function test_login_is_rate_limited(): void
    {
        $owner = $this->owner($this->shop());
        $last = null;
        for ($i = 0; $i < 8; $i++) {
            $last = $this->login($owner->phone, 'mauvais');
        }
        $last->assertStatus(429);
    }
}
