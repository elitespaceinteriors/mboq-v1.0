<?php

return [
    'organization_id' => env('DEFAULT_ORGANIZATION_ID', 'elite-organization'),
    'migration_source_sha256' => strtoupper((string) env('MIGRATION_SOURCE_SHA256', '7832EE43025F69F33507B1529B0B89C63F96FEBDEF4AB2E37E4168E61AE746F7')),
    'source_import' => [
        'plan_path' => env('MBOQ_SOURCE2_PLAN_PATH', storage_path('app/private/source2-import-plan.json')),
        'plan_file_sha256' => env('MBOQ_SOURCE2_PLAN_FILE_SHA256', '2c7b2a4e9ce12431c0284e2d840d070fcca9f60df812a1719bab66b484a7b139'),
        'plan_sha256' => env('MBOQ_SOURCE2_PLAN_SHA256', '2e0050260d7081f11a93d412cba80fafe0d9260b797ab4a77a3b71dc01b4c822'),
        'supplement_sha256' => env('MBOQ_SOURCE2_SUPPLEMENT_SHA256', '5cb7d0010bfde4ce3b8fe5176897b419a969941a0f1b0317ffd4113b7477bb26'),
        'max_backup_age_seconds' => 1800,
        'max_chunk_size' => 25,
    ],
    'whatsapp_reporting_url' => env('WHATSAPP_REPORTING_URL'),
    'whatsapp_reporting_token' => env('WHATSAPP_REPORTING_TOKEN'),
    'integrations' => [
        'graph_enabled' => env('GRAPH_ENABLED', false),
        'zoho_enabled' => env('ZOHO_ENABLED', false),
        'google_contacts_enabled' => env('GOOGLE_CONTACTS_ENABLED', false),
        'meta_whatsapp_enabled' => env('META_WHATSAPP_ENABLED', false),
    ],
];
