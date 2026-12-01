<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\Transfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTenants;
use Tests\TestCase;

class SyncTest extends TestCase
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
        $this->emp = $this->employee($this->shop);
        $this->product = $this->product($this->shop);
    }

    private function saleOp(string $id, ?string $date = null): array
    {
        return ['op_id' => $id, 'type' => 'sale.create', 'payload' => ['product_id' => $this->product->id, 'amount' => 1000, 'recorded_at' => now()->subHour()->toIso8601String()] + ($date ? ['sale_date' => $date] : [])];
    }

    private function transferOp(string $id): array
    {
        return ['op_id' => $id, 'type' => 'transfer.create', 'payload' => ['type_code' => 'withdraw', 'beneficiary_phone' => '+22890123456', 'amount' => 2500]];
    }

    public function test_batch_creates_operations_and_replays_do_not_duplicate(): void
    {
        $a = $this->uuid();
        $b = $this->uuid();
        $ops = [$this->saleOp($a), $this->transferOp($b)];
        $r1 = $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => $ops])->assertOk()->json('results');
        $this->assertSame(['synced', 'synced'], array_column($r1, 'status'));
        $r2 = $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => $ops])->assertOk()->json('results');
        $this->assertSame(['duplicate', 'duplicate'], array_column($r2, 'status'));
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->count());
        $this->assertSame(1, Transfer::query()->withoutGlobalScopes()->count());
    }

    public function test_invalid_operation_is_rejected_without_blocking_the_others(): void
    {
        $bad = ['op_id' => $this->uuid(), 'type' => 'sale.create', 'payload' => ['product_id' => $this->uuid(), 'amount' => 10]];
        $good = $this->saleOp($this->uuid());
        $res = $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [$bad, $good]])->assertOk()->json('results');
        $this->assertSame('rejected', $res[0]['status']);
        $this->assertSame('synced', $res[1]['status']);
    }

    public function test_unknown_operation_types_and_oversized_batches_are_refused(): void
    {
        $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [['op_id' => $this->uuid(), 'type' => 'user.delete', 'payload' => []]]])->assertStatus(422);
        $ops = array_map(fn () => $this->saleOp($this->uuid()), range(1, 101));
        $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => $ops])->assertStatus(422);
    }

    public function test_operation_arriving_after_closure_is_parked_and_does_not_change_totals(): void
    {
        $this->actAs($this->emp)->postJson('/api/v1/closures/employee', ['date' => $this->today(), 'confirmed' => true])->assertCreated();
        $id = $this->uuid();
        $res = $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [$this->saleOp($id)]])->json('results');
        $this->assertSame('pending_reconciliation', $res[0]['status']);
        $this->assertSame(0, Sale::query()->withoutGlobalScopes()->count());
        // Rejouer ne crée pas une seconde ligne en attente.
        $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [$this->saleOp($id)]])->assertOk();
        $this->assertDatabaseCount('sync_pending_operations', 1);
        $d = $this->today();
        $this->assertSame('0.00', $this->actAs($this->owner)->getJson("/api/v1/reports?from=$d&to=$d")->json('data.sales.total'));
    }

    public function test_owner_can_accept_a_parked_operation_after_reopening_or_reject_it(): void
    {
        $this->actAs($this->emp)->postJson('/api/v1/closures/employee', ['date' => $this->today(), 'confirmed' => true]);
        $id = $this->uuid();
        $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [$this->saleOp($id)]]);

        $pending = $this->actAs($this->owner)->getJson('/api/v1/sync/pending')->assertOk()->json('data');
        $this->assertCount(1, $pending);
        $pid = $pending[0]['id'];

        // Accepter sans rouvrir la journée est impossible : elle est toujours verrouillée.
        $this->actAs($this->owner)->postJson("/api/v1/sync/pending/$pid/resolve", ['action' => 'accept'])->assertStatus(423);

        $this->actAs($this->owner)->postJson('/api/v1/closures/employee/reopen', ['date' => $this->today(), 'user_id' => $this->emp->id, 'confirmed' => true])->assertOk();
        $this->actAs($this->owner)->postJson("/api/v1/sync/pending/$pid/resolve", ['action' => 'accept'])->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertSame(1, Sale::query()->withoutGlobalScopes()->count());
    }

    public function test_employee_cannot_resolve_pending_operations_and_owner_can_reject(): void
    {
        $this->actAs($this->emp)->postJson('/api/v1/closures/employee', ['date' => $this->today(), 'confirmed' => true]);
        $this->actAs($this->emp)->postJson('/api/v1/sync/batch', ['operations' => [$this->saleOp($this->uuid())]]);
        $pid = $this->actAs($this->owner)->getJson('/api/v1/sync/pending')->json('data.0.id');
        $this->actAs($this->emp)->getJson('/api/v1/sync/pending')->assertStatus(403);
        $this->actAs($this->emp)->postJson("/api/v1/sync/pending/$pid/resolve", ['action' => 'accept'])->assertStatus(403);
        $this->actAs($this->owner)->postJson("/api/v1/sync/pending/$pid/resolve", ['action' => 'reject', 'note' => 'doublon'])->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_sync_respects_permissions_per_operation(): void
    {
        $limited = $this->employee($this->shop, [\App\Enums\Permission::SalesCreate]);
        $res = $this->actAs($limited)->postJson('/api/v1/sync/batch', ['operations' => [$this->transferOp($this->uuid())]])->json('results');
        $this->assertSame('rejected', $res[0]['status']);
        $this->assertSame('forbidden', $res[0]['code']);
    }
}
