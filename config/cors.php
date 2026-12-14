<?php

use Illuminate\Support\Uri;

// Use the configured frontend origin for credentialed browser requests //
$frontendOrigin = Uri::of((string) env('FRONTEND_URL'))->origin();

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $frontendOrigin === null ? [] : [$frontendOrigin],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
