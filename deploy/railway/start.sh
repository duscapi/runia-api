#!/usr/bin/env bash
# Arranque en Railway: clave de firma, migraciones, tareas programadas y servidor.
set -euo pipefail
cd "$(dirname "$0")/../.."
: "${RUNIA_SIGNING_KEY:?Falta la variable RUNIA_SIGNING_KEY}"
: "${APP_KEY:?Falta la variable APP_KEY}"

[ "${DB_HOST:-}" != "" ] || { echo "DB_HOST está vacío. Crea la base PostgreSQL con el nombre Postgres y revisa las variables DB_."; exit 1; }
export RUNIA_ON_DEMAND="${RUNIA_ON_DEMAND:-true}"
export PGCONNECT_TIMEOUT="${PGCONNECT_TIMEOUT:-10}"
# Sin dominio, o con la referencia sin resolver, Laravel ni siquiera arranca.
if [[ ! "${APP_URL:-}" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?/?$ ]]; then
  export APP_URL="https://${RAILWAY_PUBLIC_DOMAIN:-localhost}"
  echo "APP_URL no era válida. Uso $APP_URL"
fi

# La clave llega como variable secreta y vive en un archivo que solo lee Runia.
export RUNIA_SIGNING_KEY_PATH="${RUNIA_SIGNING_KEY_PATH:-$PWD/storage/app/private/runia-signing.key}"
(umask 077; mkdir -p "$(dirname "$RUNIA_SIGNING_KEY_PATH")"; printf '%s\n' "$RUNIA_SIGNING_KEY" > "$RUNIA_SIGNING_KEY_PATH")
chmod 600 "$RUNIA_SIGNING_KEY_PATH"
unset RUNIA_SIGNING_KEY

echo "Iniciando Runia…"
rm -f bootstrap/cache/config.php
for intento in 1 2 3 4 5; do
  php artisan migrate --force && break
  [ "$intento" = 5 ] && { echo "No se pudieron crear las tablas en $DB_HOST. El motivo está arriba."; exit 1; }
  echo "La base todavía no responde. Reintento en 5 segundos."; sleep 5
done
php artisan config:cache
# Sin tareas de fondo Runia queda en silencio y Railway puede dormirla. Con
# RUNIA_ON_DEMAND=false trabaja cada minuto y se queda siempre encendida.
if [ "$RUNIA_ON_DEMAND" != true ]; then
  (while true; do php artisan schedule:work || true; sleep 5; done) &
fi

if command -v frankenphp >/dev/null; then
  exec frankenphp run --config deploy/railway/Caddyfile --adapter caddyfile
fi
exec php -S "0.0.0.0:${PORT:-8080}" -t public public/index.php # Solo para probar sin Docker.
