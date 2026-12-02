<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\AuthenticateHubSession;
use App\Http\Middleware\RequireHubCapability;
use App\Http\Middleware\RequireHubPermission;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: null,
        apiPrefix: '',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['hub_session']);
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->isMethod('post') && $request->is('api'),
        ]);
        $middleware->alias([
            'hub.auth' => AuthenticateHubSession::class,
            'hub.capability' => RequireHubCapability::class,
            'hub.permission' => RequireHubPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
    })->create();
