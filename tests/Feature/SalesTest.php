<?php

namespace Tests\Feature;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class SalesTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private $shop;
    private $owner;
    private $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->shop = $this->shop();
        $this->owner = $this->owner($this->shop);
        $this->product = $this->product($this->shop, 'Eau minérale', '500');
    }

    public function test_amount_collected_gives_quantity_automatically(): void
    {
        $r = $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 2000])->assertCreated();
        $this->assertSame('4.000', $r->json('data.quantity'));
        $this->assertSame('2000.00', $r->json('data.amount'));
        $this->assertSame('detailed', $r->json('data.kind'));
    }

    public function test_decimal_quantity_is_supported(): void
    {
        $p = $this->product($this->shop, 'Riz', '1800');
        $r = $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $p->id, 'quantity' => 0.5])->assertCreated();
        $this->assertSame('900.00', $r->json('data.amount'));
    }

    public function test_sale_creation_is_idempotent(): void
    {
        $id = $this->uuid();
        $payload = ['id' => $id, 'product_id' => $this->product->id, 'amount' => 500];
        $this->actAs($this->owner)->postJson('/api/v1/sales', $payload)->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/sales', $payload)->assertOk();
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->where('id', $id)->count());
    }

    public function test_historical_price_is_preserved_when_the_catalog_price_changes(): void
    {
        $id = $this->uuid();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $this->product->id, 'amount' => 1000])->assertCreated();
        $this->actAs($this->owner)->patchJson("/api/v1/products/{$this->product->id}", ['unit_price' => 700])->assertOk();
        $sale = $this->actAs($this->owner)->getJson("/api/v1/sales/$id")->json('data');
        $this->assertSame('500.0000', $sale['unit_price']);
        $this->assertSame('2.000', $sale['quantity']);
    }

    public function test_editing_a_sale_keeps_its_historical_price(): void
    {
        $id = $this->uuid();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $this->product->id, 'amount' => 1000])->assertCreated();
        $this->actAs($this->owner)->patchJson("/api/v1/products/{$this->product->id}", ['unit_price' => 900]);
        $r = $this->actAs($this->owner)->patchJson("/api/v1/sales/$id", ['amount' => 1500])->assertOk();
        $this->assertSame('3.000', $r->json('data.quantity'));
        $this->assertSame(2, $r->json('data.version'));
    }

    public function test_stale_version_is_a_conflict_not_a_silent_overwrite(): void
    {
        $id = $this->uuid();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $this->product->id, 'amount' => 500])->assertCreated();
        $this->actAs($this->owner)->patchJson("/api/v1/sales/$id", ['amount' => 600, 'expected_version' => 1])->assertOk();
        $this->actAs($this->owner)->patchJson("/api/v1/sales/$id", ['amount' => 700, 'expected_version' => 1])->assertStatus(409)->assertJsonPath('code', 'version_conflict');
    }

    public function test_negative_and_future_values_are_rejected(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => -5])->assertStatus(422);
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 500, 'sale_date' => now()->addDays(3)->toDateString()])->assertStatus(422);
    }

    public function test_cancelled_sales_are_kept_but_excluded_from_totals(): void
    {
        $id = $this->uuid();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['id' => $id, 'product_id' => $this->product->id, 'amount' => 1000])->assertCreated();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 500])->assertCreated();
        $this->actAs($this->owner)->postJson("/api/v1/sales/$id/cancel", ['reason' => 'erreur'])->assertOk();
        $d = $this->today();
        $this->assertSame('500.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.total'));
        $this->assertDatabaseHas('sales', ['id' => $id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('change_log', ['entity_id' => $id, 'action' => 'cancel']);
    }

    public function test_recap_does_not_double_count(): void
    {
        // 3 500 déjà saisis en détail (7 unités), récapitulatif du soir : 6 000 => 2 500 non détaillés.
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 3500])->assertCreated();
        $r = $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [['product_id' => $this->product->id, 'mode' => 'amount', 'value' => 6000]]])->assertOk();
        $this->assertSame('2500.00', $r->json('data.0.undetailed_total'));
        $this->assertSame('6000.00', $r->json('data.0.final_total'));
        $d = $this->today();
        $this->assertSame('6000.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.total'));
        $this->assertSame('2500.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.undetailed_total'));
    }

    public function test_recap_can_be_revised_without_creating_a_second_undetailed_line(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 1000])->assertCreated();
        $entry = ['product_id' => $this->product->id, 'mode' => 'amount', 'value' => 3000];
        $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [$entry]])->assertOk();
        $entry['value'] = 4000;
        $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [$entry]])->assertOk();
        $d = $this->today();
        $this->assertSame('4000.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.total'));
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->where('kind', 'undetailed')->where('status', 'valid')->count());
    }

    public function test_recap_lower_than_detailed_requires_confirmation_and_never_goes_negative(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 3500])->assertCreated();
        $entry = ['product_id' => $this->product->id, 'mode' => 'amount', 'value' => 3000];
        $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [$entry]])->assertStatus(409)->assertJsonPath('code', 'recap_discrepancy');
        $entry['confirm_discrepancy'] = true;
        $r = $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [$entry]])->assertOk();
        $this->assertSame('0.00', $r->json('data.0.undetailed_total'));
        $this->assertTrue($r->json('data.0.discrepancy'));
        $d = $this->today();
        $this->assertSame('3500.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.total'));
    }

    public function test_undetailed_sales_cannot_be_edited_directly(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales/recap', ['entries' => [['product_id' => $this->product->id, 'mode' => 'quantity', 'value' => 4]]])->assertOk();
        $id = Sale::query()->withoutGlobalScopes()->where('kind', 'undetailed')->value('id');
        $this->actAs($this->owner)->patchJson("/api/v1/sales/$id", ['amount' => 1])->assertStatus(422)->assertJsonPath('code', 'use_recap');
    }

    public function test_calculator_commit_with_free_item_and_custom_price(): void
    {
        $r = $this->actAs($this->owner)->postJson('/api/v1/calculator/commit', [
            'confirmed' => true,
            'lines' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 450],
                ['label' => 'Sachet divers', 'quantity' => 3, 'unit_price' => 100],
            ],
        ])->assertCreated();
        $this->assertSame('900.00', $r->json('data.0.amount'));
        $this->assertSame('300.00', $r->json('data.1.amount'));
        // Le prix du catalogue n'est pas modifié par la calculatrice.
        $this->assertSame('500.0000', (string) $this->product->refresh()->unit_price);
        $d = $this->today();
        // L'article libre compte dans le total des ventes mais pas dans les statistiques par produit.
        $rep = $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data');
        $this->assertSame('1200.00', $rep['sales']['total']);
        $this->assertCount(1, $rep['by_product']);
    }

    public function test_calculator_requires_explicit_confirmation_and_free_items_need_the_calculator(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/calculator/commit', ['lines' => [['label' => 'x', 'quantity' => 1, 'unit_price' => 10]]])->assertStatus(422);
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['label' => 'Libre', 'quantity' => 1, 'amount' => 10])->assertStatus(422);
    }

    public function test_inactive_product_cannot_be_sold_and_used_product_cannot_be_deleted(): void
    {
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 500])->assertCreated();
        $this->actAs($this->owner)->deleteJson("/api/v1/products/{$this->product->id}")->assertStatus(409)->assertJsonPath('code', 'product_in_use');
        $this->actAs($this->owner)->postJson("/api/v1/products/{$this->product->id}/deactivate")->assertOk();
        $this->actAs($this->owner)->postJson('/api/v1/sales', ['product_id' => $this->product->id, 'amount' => 500])->assertStatus(422);
    }

    public function test_unused_product_can_be_deleted(): void
    {
        $p = $this->product($this->shop, 'Jetable', '100');
        $this->actAs($this->owner)->deleteJson("/api/v1/products/{$p->id}")->assertOk();
    }
}
