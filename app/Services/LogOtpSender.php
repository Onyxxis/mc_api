<?php

namespace App\Services;

use App\Services\Contracts\OtpSender;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Implémentation par défaut : e-mail via le mailer Laravel ; SMS écrit dans le journal en développement uniquement.
 * En production, brancher un fournisseur SMS en implémentant OtpSender (voir docs/DEPLOIEMENT.md).
 */
class LogOtpSender implements OtpSender
{
    public function send(string $channel, string $destination, string $message): void
    {
        if ($channel === 'email') {
            Mail::raw($message, fn ($m) => $m->to($destination)->subject(config('app.name').' - code de vérification'));

            return;
        }
        if (app()->environment('production')) {
            Log::error('Aucun fournisseur SMS configuré : le code n\'a pas été envoyé.');

            return;
        }
        Log::info('[SMS dev] '.$destination.' : '.$message);
    }
}
