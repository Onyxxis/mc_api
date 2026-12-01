<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ClosureService;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClosureController extends Controller
{
    public function __construct(private readonly ClosureService $closures, private readonly ReportService $reports) {}

    public function status(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => $this->closures->status($request->user(), $v['date'])]);
    }

    /** Récapitulatif affiché avant la clôture (ventes et transferts séparés). */
    public function recap(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'user_id' => ['nullable', 'uuid']]);
        $user = $request->user();
        $scope = $user->isOwner() ? ($v['user_id'] ?? null) : $user->id;
        if ($scope !== null && $user->isOwner() && ! User::query()->where('role', 'employee')->whereKey($scope)->exists()) {
            throw DomainRuleException::notFound('Employé introuvable.');
        }
        $withSales = $user->isOwner() || $user->hasPermission(Permission::SalesView) || $user->hasPermission(Permission::SalesCreate);
        $withTransfers = $user->isOwner() || $user->hasPermission(Permission::TransfersCreate);

        return response()->json(['data' => $this->reports->daySummary($v['date'], $scope, $withSales, $withTransfers)]);
    }

    public function closeEmployee(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'confirmed' => ['required', 'accepted']]);
        $this->closures->closeEmployee($request->user(), $v['date']);

        return response()->json(['data' => $this->closures->status($request->user(), $v['date'])], 201);
    }

    public function closeShop(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'confirmed' => ['required', 'accepted']]);
        $this->closures->closeShop($request->user(), $v['date']);

        return response()->json(['data' => $this->closures->status($request->user(), $v['date'])], 201);
    }

    public function reopenShop(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'confirmed' => ['required', 'accepted']]);
        $this->closures->reopenShop($request->user(), $v['date']);

        return response()->json(['data' => $this->closures->status($request->user(), $v['date'])]);
    }

    public function reopenEmployee(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'user_id' => ['required', 'uuid'], 'confirmed' => ['required', 'accepted']]);
        $this->closures->reopenEmployee($request->user(), $v['date'], $v['user_id']);

        return response()->json(['data' => $this->closures->status($request->user(), $v['date'])]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => $this->closures->history($user->isOwner() ? null : $user->id)]);
    }
}
