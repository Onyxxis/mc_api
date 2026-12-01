<?php

use App\Exceptions\DomainRuleException;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))));
        $middleware->alias([
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'role' => RequireRole::class,
            'account.active' => EnsureActiveAccount::class,
        ]);
        $middleware->api(prepend: [ForceHttps::class, SecurityHeaders::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->render(function (DomainRuleException $e, Request $request) {
            if ($e->status === 403) {
                try {
                    app(\App\Services\AuditLogger::class)->security('access.denied', $request->user(), ['method' => $request->method(), 'path' => $request->path(), 'code' => $e->errorCode]);
                } catch (\Throwable) {
                    // la journalisation ne doit jamais empêcher la réponse
                }
            }

            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode] + $e->extra, $e->status);
        });
        $exceptions->render(function (AuthenticationException $e) {
            return response()->json(['message' => 'Authentification requise.', 'code' => 'unauthenticated'], 401);
        });
        // Aucune trace technique n'est renvoyée au client : seul un message générique sort en production.
        $exceptions->render(function (\Laravel\Sanctum\Exceptions\MissingAbilityException $e, Request $request) {
            try {
                app(\App\Services\AuditLogger::class)->security('access.denied', $request->user(), ['method' => $request->method(), 'path' => $request->path(), 'code' => 'missing_ability']);
            } catch (\Throwable) {
            }

            return response()->json(['message' => 'Action non autorisée.', 'code' => 'forbidden'], 403);
        });
        $exceptions->dontReport([DomainRuleException::class]);
    })->create();
