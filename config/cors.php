<?php

$isProduction = env('APP_ENV', 'production') === 'production';

$extraOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => trim($origin),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

$frontendUrl = trim((string) env('FRONTEND_URL', ''));
if ($frontendUrl !== '') {
    $extraOrigins[] = rtrim($frontendUrl, '/');
}

$productionOrigins = [
    'https://frontend-grooming-new.vercel.app',
    'https://petflow.com',
    'https://www.petflow.com',
    'https://api.petflow.com',
    'https://srv1197160.hstgr.cloud',
];

$localOrigins = [
    'http://localhost:3000',
    'http://localhost:5173',
    'http://localhost:8000',
    'http://127.0.0.1:3000',
    'http://127.0.0.1:5173',
    'http://127.0.0.1:8000',
];

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | En producción solo se permiten orígenes explícitos (configurables vía
    | CORS_ALLOWED_ORIGINS / FRONTEND_URL en .env), sin wildcards *.vercel.app
    | ni orígenes localhost/HTTP.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_merge(
        $productionOrigins,
        $extraOrigins,
        $isProduction ? [] : $localOrigins
    ))),

    'allowed_origins_patterns' => $isProduction ? [] : [
        '#^http://localhost:\d+$#',
        '#^http://127\.0\.0\.1:\d+$#',
    ],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        // Multi-tenant headers (super_admin / multi-empresa)
        'X-Company-Id',
        'X-Branch-Id',
    ],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => true,

];
