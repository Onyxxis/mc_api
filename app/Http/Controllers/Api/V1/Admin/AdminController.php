<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ShopStatus;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Models\AdminAuditLog;
use App\Models\Operator;
use App\Models\SecurityEvent;
use App\Models\Shop;
use App\Models\TransferType;
use App\Models\User;
use App\Services\AdminService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Plateforme d'administration : données agrégées uniquement, actions sensibles confirmées par mot de passe. */
class AdminController extends Controller
{
    public function __construct(private readonly AdminService $admin, private readonly AuditLogger $audit) {}

    public function overview(): JsonResponse
    {
        return response()->json(['data' => $this->admin->overview()]);
    }

    public function shops(Request $request): JsonResponse
    {
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:active,suspended,disabled'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $q = Shop::query()->orderBy('name')
            ->when($v['search'] ?? null, fn ($q, $s) => $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s));

        return response()->json(ShopResource::collection($q->paginate($v['per_page'] ?? 25))->response()->getData(true));
    }

    public function showShop(string $id): JsonResponse
    {
        $shop = Shop::query()->find($id) ?? throw DomainRuleException::notFound('Boutique introuvable.');
        $owner = User::query()->withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'owner')->first();
        $employees = User::query()->withoutGlobalScopes()->where('shop_id', $shop->id)->where('role', 'employee')->count();

        return response()->json(['data' => new ShopResource($shop), 'owner' => $owner ? new UserResource($owner) : null, 'employee_count' => $employees]);
    }

    public function createShop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shop_name' => ['required', 'string', 'min:2', 'max:120'], 'owner_name' => ['required', 'string', 'min:2', 'max:120'],
            'owner_phone' => ['nullable', 'string', 'max:20', 'required_without:owner_email'],
            'owner_email' => ['nullable', 'email:rfc', 'max:190', 'required_without:owner_phone'],
            'currency' => ['sometimes', 'string', 'size:3'], 'timezone' => ['sometimes', 'timezone'],
        ]);
        $r = $this->admin->createShop($request->user(), $data);

        return response()->json(['shop' => new ShopResource($r['shop']), 'owner' => new UserResource($r['owner']), 'temporary_password' => $r['temporary_password']], 201);
    }

    public function updateShop(Request $request, string $id): JsonResponse
    {
        $shop = Shop::query()->find($id) ?? throw DomainRuleException::notFound('Boutique introuvable.');
        $data = $request->validate(['name' => ['sometimes', 'string', 'min:2', 'max:120'], 'currency' => ['sometimes', 'string', 'size:3'], 'timezone' => ['sometimes', 'timezone']]);
        $shop->forceFill($data)->save();
        $this->audit->admin($request->user(), 'shop.update', 'shop', $shop->id, null, $data);

        return response()->json(['data' => new ShopResource($shop)]);
    }

    public function setShopStatus(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['status' => ['required', 'in:active,suspended,disabled'], 'reason' => ['nullable', 'string', 'max:500'], 'password' => ['required', 'string']]);
        $this->reauth($request, $v['password']);
        $shop = Shop::query()->find($id) ?? throw DomainRuleException::notFound('Boutique introuvable.');

        return response()->json(['data' => new ShopResource($this->admin->setShopStatus($request->user(), $shop, ShopStatus::from($v['status']), $v['reason'] ?? null))]);
    }

    public function owners(Request $request): JsonResponse
    {
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $q = User::query()->withoutGlobalScopes()->where('role', 'owner')->orderBy('name')
            ->when($v['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')->orWhere('email', 'like', '%'.addcslashes($s, '%_\\').'%')));

        return response()->json(UserResource::collection($q->paginate($v['per_page'] ?? 25))->response()->getData(true));
    }

    public function setOwnerActive(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['active' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500'], 'password' => ['required', 'string']]);
        $this->reauth($request, $v['password']);

        return response()->json(['data' => new UserResource($this->admin->setOwnerActive($request->user(), $this->owner($id), (bool) $v['active'], $v['reason'] ?? null))]);
    }

    public function resetOwnerPassword(Request $request, string $id): JsonResponse
    {
        $v = $request->validate(['reason' => ['nullable', 'string', 'max:500'], 'password' => ['required', 'string']]);
        $this->reauth($request, $v['password']);

        return response()->json(['temporary_password' => $this->admin->resetOwnerPassword($request->user(), $this->owner($id), $v['reason'] ?? null)]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $rows = AdminAuditLog::query()->orderByDesc('id')->paginate(min((int) $request->query('per_page', 50), 100));

        return response()->json($rows);
    }

    public function securityEvents(Request $request): JsonResponse
    {
        $v = $request->validate(['event' => ['nullable', 'string', 'max:60']]);
        $rows = SecurityEvent::query()->when($v['event'] ?? null, fn ($q, $e) => $q->where('event', $e))->orderByDesc('id')->paginate(min((int) $request->query('per_page', 50), 100));

        return response()->json($rows);
    }

    public function referenceLists(): JsonResponse
    {
        return response()->json(['types' => TransferType::query()->orderBy('position')->get(), 'operators' => Operator::query()->orderBy('position')->get()]);
    }

    public function upsertReference(Request $request, string $kind): JsonResponse
    {
        $model = match ($kind) { 'operators' => Operator::class, 'transfer-types' => TransferType::class, default => throw DomainRuleException::notFound() };
        $v = $request->validate([
            'code' => ['required', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/'], 'label' => ['required', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'], 'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);
        $row = $model::query()->find($v['code']) ?? new $model();
        $row->forceFill(['code' => $v['code'], 'label' => $v['label'], 'is_active' => $v['is_active'] ?? true, 'position' => $v['position'] ?? 0])->save();
        $this->audit->admin($request->user(), 'reference.upsert', $kind, null, null, ['code' => $v['code']]);

        return response()->json(['data' => $row]);
    }

    /** Nouvelle saisie du mot de passe pour les actions sensibles. */
    private function reauth(Request $request, string $password): void
    {
        if (! Hash::check($password, $request->user()->password)) {
            $this->audit->security('admin.reauth_failed', $request->user());
            throw new DomainRuleException('Mot de passe incorrect.', 'wrong_password', 422);
        }
    }

    private function owner(string $id): User
    {
        return User::query()->withoutGlobalScopes()->where('role', 'owner')->find($id) ?? throw DomainRuleException::notFound('Propriétaire introuvable.');
    }
}
