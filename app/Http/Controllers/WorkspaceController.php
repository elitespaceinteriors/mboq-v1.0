<?php

namespace App\Http\Controllers;

use App\Services\MicrosoftSessionService;
use Illuminate\Http\Request;
use Throwable;

final class WorkspaceController
{
    public function __invoke(Request $request, MicrosoftSessionService $sessions)
    {
        try {
            $identity = $sessions->identity($request->cookie('hub_session'));
        } catch (Throwable) {
            $identity = null;
        }

        if (! $identity) {
            return response()->view('login')->header('Cache-Control', 'no-store')->header('X-Content-Type-Options', 'nosniff');
        }

        $host = (string) ($request->header('x-forwarded-host') ?: $request->getHost());
        $view = str_contains($host, 'designbooth') || str_contains($host, 'lime-heron-835717')
            ? 'workspace-designbooth.html'
            : 'workspace-elite.html';
        $path = resource_path('views/generated/'.$view);
        if (! is_file($path)) {
            return response('Workspace assets have not been built.', 503)->header('Cache-Control', 'no-store');
        }

        return response(file_get_contents($path), 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
