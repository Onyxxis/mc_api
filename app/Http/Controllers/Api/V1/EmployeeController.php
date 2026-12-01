<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\EmployeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Gestion des employés : réservée au propriétaire (vérifiée aussi dans le service). */
class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employees) {}

    public function index(Request $request): JsonResponse
    {
        $this->owner($request);

        return response()->json(['data' => UserResource::collection(User::query()->where('role', 'employee')->orderBy('name')->get())]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->owner($request);

        return response()->json(['data' => new UserResource($this->find($id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'required_without:email'],
            'email' => ['nullable', 'email:rfc', 'max:190', 'required_without:phone'],
            'permissions' => ['sometimes', 'array', 'max:20'],
            'permissions.*' => ['string', Rule::in(Permission::values())],
        ]);
        $r = $this->employees->create($request->user(), $data);

        // Le mot de passe temporaire n'est renvoyé qu'ici, une seule fois.
        return response()->json(['data' => new UserResource($r['user']), 'temporary_password' => $r['temporary_password']], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
        ]);

        return response()->json(['data' => new UserResource($this->employees->update($request->user(), $this->find($id), $data))]);
    }

    public function permissions(Request $request, string $id): JsonResponse
    {
        $this->owner($request);
        $data = $request->validate(['permissions' => ['present', 'array', 'max:20'], 'permissions.*' => ['string', Rule::in(Permission::values())]]);
        $employee = $this->find($id);
        $this->employees->setPermissions($request->user(), $employee, $data['permissions']);

        return response()->json(['data' => new UserResource($employee->refresh())]);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        $this->owner($request);
        $e = $this->find($id);
        $this->employees->setActive($request->user(), $e, true);

        return response()->json(['data' => new UserResource($e->refresh())]);
    }

    public function deactivate(Request $request, string $id): JsonResponse
    {
        $this->owner($request);
        $e = $this->find($id);
        $this->employees->setActive($request->user(), $e, false);

        return response()->json(['data' => new UserResource($e->refresh())]);
    }

    public function resetPassword(Request $request, string $id): JsonResponse
    {
        $this->owner($request);
        $temp = $this->employees->resetPassword($request->user(), $this->find($id));

        return response()->json(['temporary_password' => $temp]);
    }

    private function owner(Request $request): void
    {
        if (! $request->user()->isOwner()) {
            throw DomainRuleException::forbidden('Action réservée au propriétaire.');
        }
    }

    /** Recherche limitée à la boutique courante (portée globale) : un identifiant d'une autre boutique donne 404. */
    private function find(string $id): User
    {
        return User::query()->where('role', 'employee')->find($id) ?? throw DomainRuleException::notFound('Employé introuvable.');
    }
}
