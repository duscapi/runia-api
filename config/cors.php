<?php

// The panel is served from the same origin. No other origin may call this API from a browser.
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
