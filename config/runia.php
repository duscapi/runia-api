<?php

$list = fn (string $name): array => array_values(array_filter(array_map('trim', explode(',', (string) env($name, '')))));
// "off", "no" and "0" must mean no: a plain (bool) would read them as yes.
$flag = fn (string $name): bool => filter_var(env($name, false), FILTER_VALIDATE_BOOLEAN);

return [
    // Private Ed25519 key that signs every authorisation. Created by runia:keys. Never distribute it.
    'signing_key_path' => env('RUNIA_SIGNING_KEY_PATH', storage_path('app/private/runia-signing.key')),
    // Runtime lease of programs that validate every minute; their verifiers reject anything longer than 900 s.
    'lease_seconds' => max(120, min(900, (int) env('RUNIA_LEASE_SECONDS', 300))),
    // Programs with SDK rc.8 or later ask once a day and may keep working without Internet for these days (2 to 7).
    'offline_days' => max(2, min(7, (int) env('RUNIA_OFFLINE_DAYS', 7))),
    'owner_session_seconds' => 28800,
    // Behind a proxy such as Railway every request comes from it: without this all customers would share one rate limit.
    'trust_proxy' => $flag('RUNIA_TRUST_PROXY'),
    // The months of the reports follow the owner's calendar, not UTC.
    'timezone' => env('RUNIA_TIMEZONE', 'America/Lima'),
    'admin_cidrs' => $list('RUNIA_ADMIN_CIDRS'),
    // No scheduler: periodic work runs with real requests so an idle host can sleep.
    'on_demand' => $flag('RUNIA_ON_DEMAND'),
    'docs_enabled' => $flag('RUNIA_DOCS_ENABLED'),
    // Also opened per product in the panel. Products whose uploaded apps anyone can download, by code: "cajita". Empty: none.
    'public_downloads' => $list('RUNIA_PUBLIC_DOWNLOADS'),
    // Free accounts that customers can open from a product in 24 hours, all products together.
    'signup_daily' => max(0, (int) env('RUNIA_SIGNUP_DAILY', 50)),
    // Accounts of the app (Supabase Auth). Both values are public; without them plans work only with keys.
    'accounts' => ['url' => trim((string) env('RUNIA_ACCOUNTS_URL', '')), 'key' => trim((string) env('RUNIA_ACCOUNTS_KEY', ''))],
    'backup_dir' => env('RUNIA_BACKUP_DIR', ''),
    'backup_recipients' => env('RUNIA_BACKUP_RECIPIENTS', ''),
];
