<?php

return [
    'central_domains' => array_filter(explode(',', (string) env(
        'TENANCY_CENTRAL_DOMAINS',
        parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost',
    ))),

    'admin_database' => env('TENANT_ADMIN_DATABASE', 'postgres'),

    'database' => [
        'host' => env('TENANT_DB_HOST', env('DB_HOST', '127.0.0.1')),
        'port' => env('TENANT_DB_PORT', env('DB_PORT', 5432)),
        'username' => env('TENANT_DB_USERNAME', env('DB_USERNAME', 'postgres')),
        'credential_secret_ref' => env('TENANT_DB_SECRET_REF', 'local-env:DB_PASSWORD'),
        'sslmode' => env('TENANT_DB_SSLMODE', env('DB_SSLMODE', 'prefer')),
        'prefix' => env('TENANT_DB_PREFIX', 'reloj_'),
    ],

    'labor_policies' => [
        '2026' => env('LFT_MX_2026_POLICY_JSON'),
        '2027' => env('LFT_MX_2027_POLICY_JSON'),
    ],
];
