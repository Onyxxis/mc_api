<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** En production, toute requête non chiffrée est refusée (le TLS est terminé par le proxy de confiance). */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        // if (app()->environment('production') && ! $request->isSecure()) {
        if (config('mcom.require_https') && app()->environment('production') && ! $request->isSecure()) {
            return response()->json(['message' => 'HTTPS obligatoire.', 'code' => 'https_required'], 426);
        }

        return $next($request);
    }
}
