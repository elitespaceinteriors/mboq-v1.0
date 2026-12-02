<?php

namespace App\Http\Controllers;

use App\Services\AccessControlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AccessController
{
    public function me(Request $request, AccessControlService $access): JsonResponse
    {
        $identity = $request->attributes->get('hub_identity');
        $context = $request->attributes->get('policy_context');

        return response()->json([
            'identity' => ['id' => $identity['id'], 'email' => $identity['email'], 'role' => $identity['role']],
            'permissions' => $access->effectivePermissions($context),
        ]);
    }

    public function registry(AccessControlService $access): JsonResponse
    {
        return response()->json(['features' => $access->registry()]);
    }
}
