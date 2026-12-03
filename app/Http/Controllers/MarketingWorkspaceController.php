<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

final class MarketingWorkspaceController
{
    public function __invoke(): Response
    {
        return response()->view('marketing-workspace')->withHeaders([
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
