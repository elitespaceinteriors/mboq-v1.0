<?php

namespace App\Http\Middleware;

use App\Services\AccessControlService;
use App\Services\MicrosoftSessionService;
use Closure;
use Illuminate\Http\Request;
use Throwable;

final class AuthenticateHubSession
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $identity = app(MicrosoftSessionService::class)->identity($request->cookie('hub_session'));
        } catch (Throwable) {
            $identity = null;
        }

        if (! is_array($identity) || ! isset($identity['id'], $identity['email'], $identity['role'])) {
            return response()->json(['error' => 'unauthorized'], 401)->header('Cache-Control', 'no-store');
        }

        $request->attributes->set('hub_identity', $identity);
        $request->attributes->set('policy_context', app(AccessControlService::class)->context($identity));

        return $next($request)
            ->header('Cache-Control', 'no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
