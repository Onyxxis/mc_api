<?php

namespace App\Services;

use App\Domain\PhoneNormalizer;
use App\Enums\Role;
use App\Exceptions\DomainRuleException;
use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;

class AuthService
{
    private const MAX_FAILURES = 5;

    public function __construct(
        private readonly MfaService $mfa,
        private readonly AuditLogger $audit,
        private readonly Contracts\OtpSender $otp,
    ) {}

    public function findByIdentifier(string $identifier): ?User
    {
        $identifier = trim($identifier);
        if (PhoneNormalizer::looksLikeEmail($identifier)) {
            return User::query()->where('email', mb_strtolower($identifier))->first();
        }
        $phone = PhoneNormalizer::normalize($identifier, (string) config('mcom.default_country_code'));

        return $phone === null ? null : User::query()->where('phone', $phone)->first();
    }

    /**
     * @return array{token: string, user: User, abilities: list<string>, expires_at: \DateTimeInterface}
     */
    public function login(string $identifier, string $password, string $deviceName, ?string $mfaCode = null): array
    {
        $user = $this->findByIdentifier($identifier);

        if ($user === null) {
            Hash::check($password, self::dummyHash()); // égalise le temps de réponse
            $this->audit->security('login.failed', null, ['reason' => 'unknown_account']);
            $this->invalid();
        }
        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            $this->audit->security('login.blocked_locked', $user);
            $this->invalid();
        }
        if (! Hash::check($password, $user->password)) {
            $this->registerFailure($user);
            $this->invalid();
        }

        // Mot de passe correct : on peut annoncer précisément l'état du compte.
        if (! $user->is_active) {
            $this->audit->security('login.denied_inactive', $user);
            throw new DomainRuleException('Ce compte est désactivé. Contactez le propriétaire de la boutique.', 'account_disabled', 403);
        }
        if (! $user->isSuperadmin() && ! $user->shop?->isActive()) {
            $this->audit->security('login.denied_shop_inactive', $user);
            throw new DomainRuleException('Cette boutique est suspendue ou désactivée. Contactez l\'administrateur.', 'shop_unavailable', 403);
        }

        $abilities = ['shop'];
        $ttlMinutes = (int) config('mcom.token_ttl_minutes.mobile');
        if ($user->isSuperadmin()) {
            $ttlMinutes = (int) config('mcom.token_ttl_minutes.admin');
            if ($user->mfa_enabled) {
                if ($mfaCode === null || ! $this->mfa->verify($user, $mfaCode)) {
                    if ($mfaCode !== null) {
                        $this->registerFailure($user);
                    }
                    throw new DomainRuleException('Code de double authentification requis.', 'mfa_required', 401);
                }
                $abilities = ['admin'];
            } else {
                // MFA obligatoire pour le superadministrateur : session limitée à l'enrôlement.
                $abilities = ['mfa:setup'];
                $ttlMinutes = 15;
            }
        }

        $user->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now()])->save();
        $issued = $this->issueToken($user, $deviceName, $abilities, $ttlMinutes);
        $this->audit->security('login.success', $user, ['abilities' => $abilities]);

        return ['token' => $issued->plainTextToken, 'user' => $user, 'abilities' => $abilities, 'expires_at' => $issued->accessToken->expires_at];
    }

    public function issueToken(User $user, string $deviceName, array $abilities, int $ttlMinutes): NewAccessToken
    {
        $new = $user->createToken(Str::limit($deviceName, 100, ''), $abilities, now()->addMinutes($ttlMinutes));
        $new->accessToken->forceFill([
            'ip_address' => request()?->ip(),
            'user_agent' => Str::limit((string) request()?->userAgent(), 250, ''),
        ])->save();

        return $new;
    }

    /** Remplace le jeton courant par un nouveau (rotation). */
    public function refresh(User $user, string $currentTokenId, string $deviceName): NewAccessToken
    {
        $abilities = $user->isSuperadmin() ? ['admin'] : ['shop'];
        $ttl = (int) config($user->isSuperadmin() ? 'mcom.token_ttl_minutes.admin' : 'mcom.token_ttl_minutes.mobile');
        $new = $this->issueToken($user, $deviceName, $abilities, $ttl);
        $user->tokens()->where('id', $currentTokenId)->delete();

        return $new;
    }

    public function changePassword(User $user, string $current, string $new, ?string $keepTokenId): void
    {
        if (! Hash::check($current, $user->password)) {
            throw new DomainRuleException('Mot de passe actuel incorrect.', 'wrong_password', 422);
        }
        DB::transaction(function () use ($user, $new, $keepTokenId) {
            $user->forceFill(['password' => $new, 'must_change_password' => false])->save();
            $user->tokens()->when($keepTokenId, fn ($q) => $q->where('id', '!=', $keepTokenId))->delete();
        });
        $this->audit->security('password.changed', $user);
    }

    /** Réponse identique que le compte existe ou non (anti-énumération). */
    public function requestReset(string $identifier): void
    {
        $user = $this->findByIdentifier($identifier);
        if ($user === null || ! $user->is_active) {
            $this->audit->security('password.reset_requested_unknown');

            return;
        }
        $code = (string) random_int(100000, 999999);
        PasswordResetCode::query()->where('user_id', $user->id)->whereNull('used_at')->delete();
        PasswordResetCode::query()->forceCreate([
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes((int) config('mcom.otp_ttl_minutes')),
        ]);
        $channel = $user->email && PhoneNormalizer::looksLikeEmail($identifier) ? 'email' : ($user->phone ? 'sms' : 'email');
        $dest = $channel === 'email' ? $user->email : $user->phone;
        $this->otp->send($channel, (string) $dest, "Votre code de réinitialisation : {$code}. Valable ".config('mcom.otp_ttl_minutes').' minutes.');
        $this->audit->security('password.reset_requested', $user);
    }

    public function reset(string $identifier, string $code, string $newPassword): void
    {
        $user = $this->findByIdentifier($identifier);
        $row = $user === null ? null : PasswordResetCode::query()->where('user_id', $user->id)
            ->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first();

        if ($user === null || $row === null || $row->attempts >= 5) {
            $this->audit->security('password.reset_failed');
            throw new DomainRuleException('Code invalide ou expiré.', 'invalid_code', 422);
        }
        if (! Hash::check($code, $row->code_hash)) {
            $row->increment('attempts');
            $this->audit->security('password.reset_failed', $user);
            throw new DomainRuleException('Code invalide ou expiré.', 'invalid_code', 422);
        }

        DB::transaction(function () use ($user, $row, $newPassword) {
            $row->forceFill(['used_at' => now()])->save();
            $user->forceFill(['password' => $newPassword, 'must_change_password' => false, 'failed_logins' => 0, 'locked_until' => null])->save();
            $user->tokens()->delete();
        });
        $this->audit->security('password.reset_done', $user);
    }

    private function registerFailure(User $user): void
    {
        $failures = $user->failed_logins + 1;
        $lock = $failures >= self::MAX_FAILURES ? now()->addMinutes(min(60, 5 * ($failures - self::MAX_FAILURES + 1))) : null;
        $user->forceFill(['failed_logins' => $failures, 'locked_until' => $lock])->save();
        $this->audit->security('login.failed', $user, ['failures' => $failures]);
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(16));
    }

    private function invalid(): never
    {
        throw new DomainRuleException('Identifiants invalides ou compte temporairement verrouillé.', 'invalid_credentials', 401);
    }

    public static function randomPassword(): string
    {
        // 12 caractères sans ambiguïté visuelle (pas de 0/O, 1/l/I).
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out.'7';
    }
}
