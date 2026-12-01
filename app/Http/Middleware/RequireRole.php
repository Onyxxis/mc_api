<?php

namespace App\Http\Middleware;

use App\Exceptions\DomainRuleException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Usage : ->middleware('role:owner,employee'). Refus par défaut. */
class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if ($user === null || ! in_array($user->role->value, $roles, true)) {
            throw DomainRuleException::forbidden();
        }

        return $next($request);
    }
}
