<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\TransferResource;
use App\Models\Operator;
use App\Models\Transfer;
use App\Models\TransferType;
use App\Services\ReportService;
use App\Services\TransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TransferController extends Controller
{
    public function __construct(private readonly TransferService $transfers, private readonly ReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Transfer::class);
        $v = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'type_code' => ['nullable', 'string', 'max:30'], 'search' => ['nullable', 'string', 'max:60'], 'user_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:valid,cancelled'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = Transfer::query()->with('user:id,name')->orderByDesc('transfer_at');
        $user = $request->user();
        if (! $user->isOwner()) {
            $q->where('user_id', $user->id);
        } elseif (! empty($v['user_id'])) {
            $q->where('user_id', $v['user_id']);
        }
        $q->when($v['date'] ?? null, fn ($q, $d) => $q->whereDate('business_date', $d))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->whereDate('business_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->whereDate('business_date', '<=', $d))
            ->when($v['type_code'] ?? null, fn ($q, $t) => $q->where('type_code', $t))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('beneficiary_phone', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('beneficiary_name', 'like', '%'.addcslashes($s, '%_\\').'%')));

        return response()->json(TransferResource::collection($q->paginate($v['per_page'] ?? 50))->response()->getData(true));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $t = $this->find($id);
        Gate::authorize('view', $t);

        return response()->json(['data' => new TransferResource($t)]);
    }

    /** Résumé de la journée (écran « Transferts du jour »). */
    public function daySummary(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Transfer::class);
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $userId = $request->user()->isOwner() ? null : $request->user()->id;

        return response()->json(['data' => $this->reports->summary($v['date'], $v['date'], $userId, false, true)['transfers']]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['nullable', 'uuid'], 'type_code' => ['required', 'string', 'max:30'],
            'beneficiary_phone' => ['required', 'string', 'max:25'], 'beneficiary_name' => ['nullable', 'string', 'max:120'],
            'operator_code' => ['nullable', 'string', 'max:30'], 'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'transfer_at' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:500'], 'recorded_at' => ['nullable', 'date'],
        ]);
        $r = $this->transfers->create($request->user(), $data);

        return response()->json(['data' => new TransferResource($r['transfer'])], $r['duplicate'] ? 200 : 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'type_code' => ['sometimes', 'string', 'max:30'], 'beneficiary_phone' => ['sometimes', 'string', 'max:25'],
            'beneficiary_name' => ['sometimes', 'nullable', 'string', 'max:120'], 'operator_code' => ['sometimes', 'nullable', 'string', 'max:30'],
            'amount' => ['sometimes', 'numeric', 'gt:0', 'max:999999999'], 'transfer_at' => ['sometimes', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'], 'expected_version' => ['sometimes', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => new TransferResource($this->transfers->update($request->user(), $this->find($id), $data))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => new TransferResource($this->transfers->cancel($request->user(), $this->find($id), $data['reason'] ?? null))]);
    }

    public function reference(): JsonResponse
    {
        return response()->json([
            'types' => TransferType::query()->where('is_active', true)->orderBy('position')->get(['code', 'label']),
            'operators' => Operator::query()->where('is_active', true)->orderBy('position')->get(['code', 'label']),
        ]);
    }

    private function find(string $id): Transfer
    {
        return Transfer::query()->with('user:id,name')->find($id) ?? throw DomainRuleException::notFound('Transfert introuvable.');
    }
}
