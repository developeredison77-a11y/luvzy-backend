<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_filter(array_merge(
        in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? ['http://localhost:5173', 'http://127.0.0.1:5173', 'http://localhost:4173', 'http://127.0.0.1:4173']
            : [],
        array_filter(array_map('trim', explode(',', (string) env('LUVZY_WEB_ORIGINS', ''))), static fn (string $origin): bool => $origin !== '' && $origin !== '*'),
    )),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['ETag', 'Content-Language'],
    'max_age' => 600,
    'supports_credentials' => true,
];
