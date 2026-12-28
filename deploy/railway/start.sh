#!/usr/bin/env bash
# Arranque en Railway: clave de firma, migraciones, tareas programadas y servidor.
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${RUNIA_SIGNING_KEY:?Falta la variable RUNIA_SIGNING_KEY}"
: "${APP_KEY:?Falta la variable APP_KEY}"

# La clave llega como variable secreta y vive en un archivo que solo lee Runia.
export RUNIA_SIGNING_KEY_PATH="${RUNIA_SIGNING_KEY_PATH:-$PWD/storage/app/private/runia-signing.key}"
(umask 077; mkdir -p "$(dirname "$RUNIA_SIGNING_KEY_PATH")"; printf '%s\n' "$RUNIA_SIGNING_KEY" > "$RUNIA_SIGNING_KEY_PATH")
chmod 600 "$RUNIA_SIGNING_KEY_PATH"
unset RUNIA_SIGNING_KEY

php artisan config:clear >/dev/null
for intento in 1 2 3 4 5; do
  php artisan migrate --force && break
  [ "$intento" = 5 ] && exit 1
  echo "La base todavía no responde. Reintento en 5 segundos."; sleep 5
done
php artisan config:cache
# Si las tareas se caen vuelven a empezar; sin ellas la comprobación de salud falla.
(while true; do php artisan schedule:work || true; sleep 5; done) &

if command -v frankenphp >/dev/null; then
  exec frankenphp php-server --root public/ --listen ":${PORT:-8080}"
fi
exec php -S "0.0.0.0:${PORT:-8080}" -t public public/index.php # Solo para probar sin Docker.
