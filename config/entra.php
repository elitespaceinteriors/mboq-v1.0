<?php

return [
    'tenant_id' => env('MS_TENANT_ID', '51bb2fa7-c3d6-4645-92a1-2a77aadec937'),
    'client_id' => env('MS_CLIENT_ID', '40220b17-b645-4e2f-b30c-1ab400db45e4'),
    'redirect_uri' => env('MS_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/'),
    'admin_group_id' => strtolower((string) env('MS_ADMIN_GROUP_ID', '')),
    'manager_group_id' => strtolower((string) env('MS_MANAGER_GROUP_ID', '')),
    'jwks_cache_minutes' => 360,
    'session_lifetime_minutes' => 480,
];
