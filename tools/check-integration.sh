#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
[[ -f vendor/autoload.php ]] || { echo 'Ejecuta composer install primero'; exit 1; }
php artisan config:clear
# phpunit.xml forces isolated runia_control_test. Existing feature tests additionally check actual current_database().
php tools/check-crypto.php
php tools/check-distribution.php
php tools/check-totp.php
php tools/check-key-storage.php
php artisan test
composer audit --locked
