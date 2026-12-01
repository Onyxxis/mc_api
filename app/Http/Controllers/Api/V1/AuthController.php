<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShopResource;
use App\Http\Resources\UserResource;
use App\Services\AuditLogger;
use App\Services\AuthService;
use App\Services\MfaService;
use App\Models\NotificationSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly MfaService $mfa,
        private readonly AuditLogger $audit,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:100'],
            'mfa_code' => ['nullable', 'string', 'size:6'],
        ]);
        $r = $this->auth->login($data['identifier'], $data['password'], $data['device_name'], $data['mfa_code'] ?? null);

        return response()->json([
            'token' => $r['token'], 'token_type' => 'Bearer', 'abilities' => $r['abilities'], 'expires_at' => $r['expires_at'],
            'user' => new UserResource($r['user']),
            'shop' => $r['user']->shop ? new ShopResource($r['user']->shop) : null,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        $this->audit->security('logout', $request->user());

        return response()->json(['message' => 'Déconnecté.']);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();
        $this->audit->security('logout_all', $request->user());

        return response()->json(['message' => 'Toutes les sessions ont été fermées.']);
    }

    public function me(Request $request): JsonResponse
    {
        $u = $request->user();

        return response()->json([
            'user' => new UserResource($u),
            'shop' => $u->shop ? new ShopResource($u->shop) : null,
            'abilities' => $u->currentAccessToken()->abilities,
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $request->validate(['device_name' => ['required', 'string', 'max:100']]);
        $token = $request->user()->currentAccessToken();
        $new = $this->auth->refresh($request->user(), (string) $token->id, $request->string('device_name')->toString());

        return response()->json(['token' => $new->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $new->accessToken->expires_at]);
    }

    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()->id;

        return response()->json(['data' => $request->user()->tokens()->orderByDesc('last_used_at')->get()->map(fn ($t) => [
            'id' => $t->id, 'device' => $t->name, 'ip_address' => $t->ip_address, 'last_used_at' => $t->last_used_at,
            'created_at' => $t->created_at, 'expires_at' => $t->expires_at, 'current' => $t->id === $current,
        ])]);
    }

    public function revokeSession(Request $request, string $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->where('id', $id)->delete();
        if (! $deleted) {
            throw DomainRuleException::notFound();
        }
        $this->audit->security('session.revoked', $request->user());

        return response()->json(['message' => 'Session révoquée.']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'max:255', Password::defaults(), 'different:current_password'],
        ]);
        $this->auth->changePassword($request->user(), $data['current_password'], $data['new_password'], (string) $request->user()->currentAccessToken()->id);

        return response()->json(['message' => 'Mot de passe modifié.']);
    }

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:190']]);
        $this->auth->requestReset($data['identifier']);

        // Réponse identique que le compte existe ou non.
        return response()->json(['message' => 'Si ce compte existe, un code de vérification vient d\'être envoyé.'], 202);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:190'],
            'code' => ['required', 'string', 'size:6'],
            'new_password' => ['required', 'string', 'max:255', Password::defaults()],
        ]);
        $this->auth->reset($data['identifier'], $data['code'], $data['new_password']);

        return response()->json(['message' => 'Mot de passe réinitialisé. Vous pouvez vous connecter.']);
    }

    public function mfaBegin(Request $request): JsonResponse
    {
        return response()->json($this->mfa->begin($request->user()));
    }

    /** Active le MFA puis remplace la session d'enrôlement par une session complète. */
    public function mfaConfirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'size:6'], 'device_name' => ['required', 'string', 'max:100']]);
        $user = $request->user();
        $this->mfa->confirm($user, $data['code']);
        $user->tokens()->delete();
        $new = $this->auth->issueToken($user, $data['device_name'], ['admin'], (int) config('mcom.token_ttl_minutes.admin'));

        return response()->json(['token' => $new->plainTextToken, 'token_type' => 'Bearer', 'abilities' => ['admin'], 'expires_at' => $new->accessToken->expires_at]);
    }

    public function notificationSettings(Request $request): JsonResponse
    {
        $s = NotificationSetting::query()->firstOrCreate(['user_id' => $request->user()->id]);

        return response()->json(['closure_reminder' => $s->closure_reminder, 'reminder_time' => $s->reminder_time]);
    }

    public function updateNotificationSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['closure_reminder' => ['required', 'boolean'], 'reminder_time' => ['required', 'date_format:H:i']]);
        $s = NotificationSetting::query()->firstOrCreate(['user_id' => $request->user()->id]);
        $s->forceFill($data)->save();

        return response()->json(['closure_reminder' => $s->closure_reminder, 'reminder_time' => $s->reminder_time]);
    }

    public function updateLocale(Request $request): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', 'in:fr,en']]);
        $request->user()->forceFill(['locale' => $data['locale']])->save();

        return response()->json(['locale' => $data['locale']]);
    }
}
