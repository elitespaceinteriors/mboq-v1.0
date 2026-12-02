<?php

return [
    'organization_id' => env('DEFAULT_ORGANIZATION_ID', 'elite-organization'),
    'migration_source_sha256' => strtoupper((string) env('MIGRATION_SOURCE_SHA256', '7832EE43025F69F33507B1529B0B89C63F96FEBDEF4AB2E37E4168E61AE746F7')),
    'whatsapp_reporting_url' => env('WHATSAPP_REPORTING_URL'),
    'whatsapp_reporting_token' => env('WHATSAPP_REPORTING_TOKEN'),
    'integrations' => [
        'graph_enabled' => env('GRAPH_ENABLED', false),
        'zoho_enabled' => env('ZOHO_ENABLED', false),
        'google_contacts_enabled' => env('GOOGLE_CONTACTS_ENABLED', false),
        'meta_whatsapp_enabled' => env('META_WHATSAPP_ENABLED', false),
    ],
];
