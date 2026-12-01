<?php

namespace App\Services;

use App\Exceptions\DomainRuleException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use PragmaRX\Google2FA\Google2FA;

/** MFA TOTP (RFC 6238) via une bibliothèque reconnue : aucun mécanisme cryptographique maison. */
class MfaService
{
    public function __construct(private readonly Google2FA $g2fa, private readonly AuditLogger $audit) {}

    /** @return array{secret: string, otpauth_url: string} */
    public function begin(User $user): array
    {
        if ($user->mfa_enabled) {
            throw DomainRuleException::conflict('La double authentification est déjà active.', 'mfa_already_enabled');
        }
        $secret = $this->g2fa->generateSecretKey(32);
        $user->forceFill(['mfa_secret' => $secret])->save();

        return [
            'secret' => $secret,
            'otpauth_url' => $this->g2fa->getQRCodeUrl(config('app.name'), $user->email ?? $user->phone, $secret),
        ];
    }

    public function confirm(User $user, string $code): void
    {
        if ($user->mfa_secret === null || ! $this->verify($user, $code)) {
            throw new DomainRuleException('Code invalide.', 'invalid_mfa_code', 422);
        }
        $user->forceFill(['mfa_enabled' => true])->save();
        $this->audit->security('mfa.enabled', $user);
    }

    /** Vérifie un code TOTP et refuse sa réutilisation pendant sa fenêtre de validité. */
    public function verify(User $user, string $code): bool
    {
        if ($user->mfa_secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        if (! $this->g2fa->verifyKey($user->mfa_secret, $code, 1)) {
            return false;
        }

        return Cache::add('mfa-used:'.$user->id.':'.$code, 1, 120);
    }
}
