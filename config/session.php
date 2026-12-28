<?php

return [
    'driver' => env('SESSION_DRIVER', 'database'),
    'lifetime' => (int) env('SESSION_LIFETIME', 30),
    'expire_on_close' => (bool) env('SESSION_EXPIRE_ON_CLOSE', true),
    'encrypt' => (bool) env('SESSION_ENCRYPT', true),
    // Serialises requests of the same session, so parallel panel requests cannot lose data.
    'block' => (bool) env('SESSION_BLOCK', true),
    'block_store' => null,
    'block_lock_seconds' => 10,
    'block_wait_seconds' => 10,
    'files' => storage_path('framework/sessions'),
    'connection' => null,
    'table' => 'sessions',
    'store' => null,
    'lottery' => [2, 100],
    'cookie' => env('SESSION_COOKIE', 'runia_control_session'),
    'path' => '/',
    'domain' => null,
    'secure' => (bool) env('SESSION_SECURE_COOKIE', env('APP_ENV', 'production') === 'production'),
    'http_only' => true,
    'same_site' => env('SESSION_SAME_SITE', 'lax'),
    'partitioned' => false,
];
