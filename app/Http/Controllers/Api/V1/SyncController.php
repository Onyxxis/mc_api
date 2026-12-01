<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Models\SyncPendingOperation;
use App\Services\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncController extends Controller
{
    public function __construct(private readonly SyncService $sync) {}

    public function batch(Request $request): JsonResponse
    {
        $data = SyncService::validateBatch($request->all());

        return response()->json(['results' => $this->sync->batch($request->user(), $data['operations'])]);
    }

    /** Opérations arrivées après une clôture, en attente de décision du propriétaire. */
    public function pending(Request $request): JsonResponse
    {
        if (! $request->user()->isOwner()) {
            throw DomainRuleException::forbidden('Action réservée au propriétaire.');
        }
        $rows = SyncPendingOperation::query()->where('status', 'pending')->orderBy('business_date')->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'op_id' => $r->op_id, 'type' => $r->type, 'user_id' => $r->user_id,
                'business_date' => $r->business_date->toDateString(), 'payload' => $r->payload, 'created_at' => $r->created_at,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:accept,reject'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $row = $this->sync->resolve($request->user(), $id, $v['action'], $v['target_date'] ?? null, $v['note'] ?? null);

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status]]);
    }
}
