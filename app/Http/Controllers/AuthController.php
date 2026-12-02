<?php

namespace App\Http\Controllers;

use App\Services\MicrosoftSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class AuthController
{
    public function config(MicrosoftSessionService $sessions): JsonResponse
    {
        return response()->json($sessions->config())->header('Cache-Control', 'no-store');
    }

    public function establish(Request $request, MicrosoftSessionService $sessions): JsonResponse
    {
        $input = $request->validate([
            'idToken' => ['required', 'string', 'max:32768'],
        ]);

        try {
            $session = $sessions->establish($input['idToken']);
        } catch (Throwable) {
            return response()->json(['error' => 'unauthorized'], 401)->header('Cache-Control', 'no-store');
        }

        $secure = app()->environment('production') || $request->isSecure();
        $cookie = cookie(
            'hub_session',
            $session['sessionId'],
            max(1, (int) ceil(($session['expiresAt'] - now()->timestamp) / 60)),
            '/',
            null,
            $secure,
            true,
            false,
            'lax',
        );

        return response()->json(['ok' => true])->withCookie($cookie)->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request, MicrosoftSessionService $sessions): JsonResponse
    {
        try {
            $sessions->revoke($request->cookie('hub_session'));
        } catch (Throwable) {
            // Clearing the browser cookie still completes sign-out if storage is unavailable.
        }

        return response()->json(['ok' => true])
            ->withCookie(cookie('hub_session', '', -1, '/', null, app()->environment('production') || $request->isSecure(), true, false, 'lax'))
            ->header('Cache-Control', 'no-store');
    }

    public function me(Request $request, MicrosoftSessionService $sessions): JsonResponse
    {
        try {
            $identity = $sessions->identity($request->cookie('hub_session'));
        } catch (Throwable) {
            $identity = null;
        }

        if (! $identity) {
            return response()->json(['authenticated' => false], 401)->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'authenticated' => true,
            'user' => [
                'id' => $identity['id'],
                'email' => $identity['email'],
                'name' => $identity['name'],
                'role' => $identity['role'],
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
