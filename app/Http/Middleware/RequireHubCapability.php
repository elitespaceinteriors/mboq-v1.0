<?php

namespace App\Http\Middleware;

use App\Services\AccessControlService;
use Closure;
use Illuminate\Http\Request;

final class RequireHubCapability
{
    public function handle(Request $request, Closure $next, string $capability)
    {
        $access = app(AccessControlService::class);
        $identity = $request->attributes->get('hub_identity');
        if (! is_array($identity) || ! $access->hasCapability((string) ($identity['role'] ?? ''), $capability)) {
            return response()->json(['error' => 'unauthorized'], 401)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
