<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainRuleException;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exécuté après l'authentification, à CHAQUE requête :
 *  - le compte et la boutique doivent rester actifs (effet immédiat d'une désactivation ou d'une suspension) ;
 *  - la boutique courante est déduite de l'utilisateur, jamais d'un paramètre client ;
 *  - un mot de passe temporaire doit d'abord être remplacé.
 */
class EnsureActiveAccount
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }
        if (! $user->is_active) {
            $token = $user->currentAccessToken();
            if (is_object($token) && method_exists($token, 'delete')) {
                $token->delete();
            }
            throw new DomainRuleException('Compte désactivé.', 'account_disabled', 403);
        }
        $this->tenant->set(null);
        if (! $user->isSuperadmin()) {
            if (! $user->shop?->isActive()) {
                throw new DomainRuleException('Boutique suspendue ou désactivée.', 'shop_unavailable', 403);
            }
            $this->tenant->set($user->shop_id);
        }
        if ($user->must_change_password && ! $request->routeIs('auth.*')) {
            throw new DomainRuleException('Vous devez d\'abord changer votre mot de passe temporaire.', 'password_change_required', 403);
        }

        return $next($request);
    }

    /** Remet le contexte à zéro en fin de requête (évite toute fuite entre requêtes). */
    public function terminate(Request $request, Response $response): void
    {
        $this->tenant->set(null);
    }
}
