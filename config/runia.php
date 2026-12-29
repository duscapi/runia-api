<?php

$list = fn (string $name): array => array_values(array_filter(array_map('trim', explode(',', (string) env($name, '')))));

return [
    // Private Ed25519 key that signs every authorisation. Created by runia:keys. Never distribute it.
    'signing_key_path' => env('RUNIA_SIGNING_KEY_PATH', storage_path('app/private/runia-signing.key')),
    // Runtime lease; the verifiers reject anything longer than 900 s.
    'lease_seconds' => max(120, min(900, (int) env('RUNIA_LEASE_SECONDS', 300))),
    'owner_session_seconds' => 28800,
    'admin_cidrs' => $list('RUNIA_ADMIN_CIDRS'),
    // No scheduler: periodic work runs with real requests so an idle host can sleep.
    'on_demand' => (bool) env('RUNIA_ON_DEMAND', false),
    'docs_enabled' => (bool) env('RUNIA_DOCS_ENABLED', false),
    // Products whose uploaded apps anyone can download, by code: "cajazo". Empty: none.
    'public_downloads' => $list('RUNIA_PUBLIC_DOWNLOADS'),
    'backup_dir' => env('RUNIA_BACKUP_DIR', ''),
    'backup_recipients' => env('RUNIA_BACKUP_RECIPIENTS', ''),
];
