<?php

namespace App\Http\Middleware;

use App\Services\Integration\Integrations;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The screens of API & Integration wait for the module's migration. */
class IntegrationReady
{
    public function handle(Request $request, Closure $next): Response
    {
        return Integrations::ready() ? $next($request)
            : response()->json(['message' => 'API & Integration belum aktif di server ini: migration-nya belum dijalankan.'], 503);
    }
}
