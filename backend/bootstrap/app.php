<?php

use App\Http\Middleware\BlockPublicTunnel;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\LogUserActivity;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Cloudflare Tunnel, cloudflared runs on this machine and connects
        // from loopback: only it may tell us the visitor's IP (X-Forwarded-For,
        // whose last entry Cloudflare's edge sets) and scheme. Any other client
        // — LAN PCs hitting :8001 directly — has its forwarded headers ignored,
        // so a forged X-Forwarded-For can't dodge the per-IP login limits.
        // Which proxies are trusted: STOCKWISE_TRUSTED_PROXIES (default loopback), read per request by
        // App\Http\Middleware\TrustProxies — on Google Cloud the load balancer's ranges go there.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->replace(\Illuminate\Http\Middleware\TrustProxies::class, \App\Http\Middleware\TrustProxies::class);

        // Office network only while storage/framework/public-access-off exists (stockwise:public on|off)
        $middleware->prepend(BlockPublicTunnel::class);

        // User Log: every change a signed-in user sends (create / edit / delete / actions), with its outcome
        $middleware->appendToGroup('api', LogUserActivity::class);

        $middleware->alias([
            'permission' => CheckPermission::class,
            // /api/v1 for other systems (API key), and the screens that manage it
            'integration.api' => \App\Http\Middleware\IntegrationGateway::class,
            'integration.ready' => \App\Http\Middleware\IntegrationReady::class,
            // Sanctum token abilities (distinct from human RBAC's `permission:` alias above).
            'abilities' => CheckAbilities::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // API requests are always stateless JSON: never redirect a guest to a
        // (non-existent) login route.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });

        // Laravel's ValidationException hardcodes its top-level "message" to
        // the literal string "The given data was invalid." (not a real
        // translation key, so lang/id/validation.php can't reach it) — swap
        // it for an Indonesian summary. The per-field "errors" (the part the
        // frontend actually shows the user, see apiErrorMessage()) already
        // come out localized via lang/id/validation.php untouched here.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Data yang dikirim tidak valid. Periksa kembali isian yang ditandai.',
                    'errors' => $e->errors(),
                ], $e->status);
            }
        });
    })->create();
