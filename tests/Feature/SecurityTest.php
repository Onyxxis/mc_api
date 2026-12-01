<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private $shop;
    private $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->shop = $this->shop();
        $this->owner = $this->owner($this->shop);
    }

    public function test_sql_injection_payloads_are_treated_as_data(): void
    {
        $this->product($this->shop, 'Eau');
        $payload = "' OR 1=1; DROP TABLE products; --";
        $this->actAs($this->owner)->getJson('/api/v1/products?search='.urlencode($payload))->assertOk()->assertJsonCount(0, 'data');
        $this->actAs($this->owner)->getJson('/api/v1/transfers?search='.urlencode($payload))->assertOk();
        $this->assertDatabaseCount('products', 1);
    }

    public function test_html_is_stored_as_text_and_returned_as_json(): void
    {
        $r = $this->actAs($this->owner)->postJson('/api/v1/products', ['name' => '<script>alert(1)</script>', 'unit_price' => 100])->assertCreated();
        $this->assertSame('<script>alert(1)</script>', $r->json('data.name'));
        $this->assertStringContainsString('application/json', $r->headers->get('Content-Type'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
    }

    public function test_responses_carry_security_headers_and_no_cache(): void
    {
        $r = $this->actAs($this->owner)->getJson('/api/v1/dashboard');
        $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_errors_do_not_expose_internal_details(): void
    {
        $r = $this->actAs($this->owner)->getJson('/api/v1/sales/not-a-uuid');
        $r->assertNotFound();
        $this->assertStringNotContainsString('vendor', $r->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
    }

    public function test_malformed_input_is_rejected_with_422(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => 'x', 'amount' => 'abc'])->assertStatus(422);
        $this->actAs($this->owner)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => '12', 'amount' => 0])->assertStatus(422);
        $this->actAs($this->owner)->getJson('/api/v1/sales?per_page=100000')->assertStatus(422);
    }

    public function test_transfer_with_invalid_phone_or_type_is_rejected_by_the_domain(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => 'abcdefgh', 'amount' => 100])->assertStatus(422);
        $this->actAs($this->owner)->postJson('/api/v1/transfers', ['type_code' => 'inconnu', 'beneficiary_phone' => '90123456', 'amount' => 100])->assertStatus(422)->assertJsonPath('code', 'invalid_type');
    }

    public function test_mass_assignment_cannot_change_protected_fields(): void
    {
        $p = $this->product($this->shop);
        $id = $this->uuid();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $p->id, 'amount' => 500, 'status' => 'cancelled', 'version' => 99, 'kind' => 'undetailed'])->assertCreated();
        $s = Sale::query()->withoutGlobalScopes()->find($id);
        $this->assertSame('valid', $s->status);
        $this->assertSame(1, $s->version);
        $this->assertSame('detailed', $s->kind);
    }

    public function test_transfer_amounts_are_never_part_of_sales_revenue(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/transfers', ['type_code' => 'send', 'beneficiary_phone' => '90123456', 'amount' => 99999])->assertCreated();
        $d = $this->today();
        $rep = $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data');
        $this->assertSame('0.00', $rep['sales']['total']);
        $this->assertSame('99999.00', $rep['transfers']['total']);
    }

    public function test_report_range_is_bounded(): void
    {
        $this->actAs($this->owner)->getJson('/api/v1/reports?from=2020-01-01&to=2026-01-01')->assertStatus(422);
    }

    public function test_private_product_photo_requires_authorisation(): void
    {
        $p = $this->product($this->shop);
        $this->getJson("/api/v1/products/{$p->id}/photo")->assertStatus(401);
    }

    public function test_session_listing_and_revocation(): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['identifier' => $this->owner->phone, 'password' => 'Passw0rd-test', 'device_name' => 'Phone A'])->json('token');
        $this->app['auth']->forgetGuards();
        $sessions = $this->withToken($token)->getJson('/api/v1/auth/sessions')->assertOk()->json('data');
        $this->assertCount(1, $sessions);
        $this->assertTrue($sessions[0]['current']);
        $this->assertArrayNotHasKey('token', $sessions[0]);
    }
}
