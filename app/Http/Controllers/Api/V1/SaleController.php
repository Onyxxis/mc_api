<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\SaleResource;
use App\Models\Sale;
use App\Services\RecapService;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SaleController extends Controller
{
    public function __construct(private readonly SaleService $sales, private readonly RecapService $recaps) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Sale::class);
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'product_id' => ['nullable', 'uuid'], 'user_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:valid,cancelled'], 'kind' => ['nullable', 'in:detailed,undetailed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = Sale::query()->with('user:id,name')->orderByDesc('sale_date')->orderByDesc('recorded_at');
        $user = $request->user();
        if (! $user->isOwner()) {
            $q->where('user_id', $user->id);          // un employé ne voit jamais les opérations des autres
        } elseif (! empty($v['user_id'])) {
            $q->where('user_id', $v['user_id']);
        }
        $q->when($v['date'] ?? null, fn ($q, $d) => $q->whereDate('sale_date', $d))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->whereDate('sale_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->whereDate('sale_date', '<=', $d))
            ->when($v['product_id'] ?? null, fn ($q, $p) => $q->where('product_id', $p))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k));

        return response()->json(SaleResource::collection($q->paginate($v['per_page'] ?? 50))->response()->getData(true));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $sale = $this->find($id);
        Gate::authorize('view', $sale);

        return response()->json(['data' => new SaleResource($sale)]);
    }

    /** Détail des saisies d'un produit pour une journée, avec totaux (écran « Détail des ventes »). */
    public function productDay(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Sale::class);
        $v = $request->validate(['product_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d']]);
        $q = Sale::query()->where('product_id', $v['product_id'])->whereDate('sale_date', $v['date'])->where('status', 'valid')->orderBy('recorded_at');
        if (! $request->user()->isOwner()) {
            $q->where('user_id', $request->user()->id);
        }
        $rows = $q->get();

        return response()->json([
            'data' => SaleResource::collection($rows),
            'totals' => [
                'amount' => (string) $rows->sum('amount'), 'quantity' => (string) $rows->sum('quantity'),
                'detailed_amount' => (string) $rows->where('kind', 'detailed')->sum('amount'),
                'undetailed_amount' => (string) $rows->where('kind', 'undetailed')->sum('amount'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->saleRules($request, false);
        $r = $this->sales->create($request->user(), $data, 'manual');

        return response()->json(['data' => new SaleResource($r['sale'])], $r['duplicate'] ? 200 : 201);
    }

    /** Enregistrement d'un calcul confirmé : plusieurs lignes, tout ou rien. */
    public function commitCalculator(Request $request): JsonResponse
    {
        $v = $request->validate([
            'sale_date' => ['nullable', 'date_format:Y-m-d'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.id' => ['nullable', 'uuid'],
            'lines.*.product_id' => ['nullable', 'uuid'],
            'lines.*.label' => ['nullable', 'string', 'max:120'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $created = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $v) {
            $out = [];
            foreach ($v['lines'] as $line) {
                $line['sale_date'] = $v['sale_date'] ?? null;
                $out[] = $this->sales->create($request->user(), array_filter($line, fn ($x) => $x !== null), 'calculator')['sale'];
            }

            return $out;
        });

        return response()->json(['data' => SaleResource::collection(collect($created))], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['sometimes', 'numeric', 'min:0', 'max:999999999'], 'amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'], 'sale_date' => ['sometimes', 'date_format:Y-m-d'],
            'expected_version' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => new SaleResource($this->sales->update($request->user(), $this->find($id), $data))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => new SaleResource($this->sales->cancel($request->user(), $this->find($id), $data['reason'] ?? null))]);
    }

    public function recap(Request $request): JsonResponse
    {
        $v = $request->validate([
            'entries' => ['required', 'array', 'min:1', 'max:200'],
            'entries.*.product_id' => ['required', 'uuid'],
            'entries.*.sale_date' => ['nullable', 'date_format:Y-m-d'],
            'entries.*.mode' => ['required', 'in:quantity,amount'],
            'entries.*.value' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'entries.*.confirm_discrepancy' => ['sometimes', 'boolean'],
        ]);
        $results = \Illuminate\Support\Facades\DB::transaction(fn () => array_map(fn ($e) => $this->recaps->apply($request->user(), $e), $v['entries']));

        return response()->json(['data' => $results]);
    }

    /** @return array<string, mixed> */
    private function saleRules(Request $request, bool $partial): array
    {
        return $request->validate([
            'id' => ['nullable', 'uuid'], 'product_id' => ['required', 'uuid'],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'sale_date' => ['nullable', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500'],
            'recorded_at' => ['nullable', 'date'],
        ]);
    }

    private function find(string $id): Sale
    {
        return Sale::query()->with('user:id,name')->find($id) ?? throw DomainRuleException::notFound('Vente introuvable.');
    }
}
