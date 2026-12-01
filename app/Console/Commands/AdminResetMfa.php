<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Récupération d'un compte superadministrateur ayant perdu son appareil MFA (accès serveur requis). */
class AdminResetMfa extends Command
{
    protected $signature = 'admin:reset-mfa {email}';

    protected $description = 'Réinitialise la double authentification d\'un superadministrateur';

    public function handle(): int
    {
        $user = User::query()->withoutGlobalScopes()->where('role', 'superadmin')->where('email', mb_strtolower($this->argument('email')))->first();
        if ($user === null) {
            $this->error('Superadministrateur introuvable.');

            return self::FAILURE;
        }
        $user->forceFill(['mfa_secret' => null, 'mfa_enabled' => false])->save();
        $user->tokens()->delete();
        $this->info('MFA réinitialisée : la prochaine connexion imposera un nouvel enrôlement.');

        return self::SUCCESS;
    }
}
