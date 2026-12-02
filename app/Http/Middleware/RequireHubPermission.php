<?php

namespace App\Http\Middleware;

use App\Services\AccessControlService;
use Closure;
use Illuminate\Http\Request;

final class RequireHubPermission
{
    public function handle(Request $request, Closure $next, string $featureKey, string $actionKey)
    {
        $access = app(AccessControlService::class);
        $context = $request->attributes->get('policy_context');
        if (! is_array($context)) {
            return response()->json(['error' => 'unauthorized'], 401)->header('Cache-Control', 'no-store');
        }

        $decision = $access->evaluate($context, $featureKey, $actionKey, [
            'organizationId' => $context['selectedOrganizationId'] ?? null,
        ]);
        if (! $decision['allowed']) {
            return response()->json(['error' => 'forbidden'], 403)->header('Cache-Control', 'no-store');
        }

        return $next($request);
    }
}
