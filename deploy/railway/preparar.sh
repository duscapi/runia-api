#!/usr/bin/env bash
# Prepara en tu PC lo que necesita Railway. Ver docs/RAILWAY.md.
#   bash deploy/railway/preparar.sh clave
#   bash deploy/railway/preparar.sh variables
#   bash deploy/railway/preparar.sh panel  'postgresql://…'
#   bash deploy/railway/preparar.sh copiar 'postgresql://…'
set -euo pipefail
cd "$(dirname "$0")/../.."
umask 077
[ -f .env ] || { echo "No encuentro .env. Ejecuta esto en tu carpeta de runia-api."; exit 1; }
leer() { sed -n "s/^$1=//p" .env | tail -n 1 | tr -d '\r' | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"; }
# Lo que se crea aquí lleva secretos: que "git add -A" no lo suba.
for f in .env .env.nube '.env.antes-*' railway-variables.txt; do
  grep -qxF "$f" .gitignore 2>/dev/null || printf '\n%s\n' "$f" >> .gitignore
done
direccion() { case "${1:-}" in postgres://*|postgresql://*) ;; *) echo "Falta la dirección de la base: DATABASE_PUBLIC_URL, entre comillas simples."; exit 1;; esac; }

APP_KEY=$(leer APP_KEY); [ -n "$APP_KEY" ] || { echo "Tu .env no tiene APP_KEY."; exit 1; }
CLAVE=$(leer RUNIA_SIGNING_KEY_PATH); CLAVE=${CLAVE:-storage/app/private/runia-signing.key}

poner() { # nombre valor
  php -r '[, $n, $v] = $argv; $t = file_get_contents(".env"); $l = "$n=$v"; $r = "/^".$n."=.*$/m";
    $t = preg_match($r, $t) ? preg_replace_callback($r, fn() => $l, $t) : rtrim($t)."\n$l\n"; file_put_contents(".env", $t);' "$1" "$2"
}

case "${1:-}" in
clave)
  # Si un intento anterior se cortó, APP_PREVIOUS_KEYS sigue ahí: se retoma sin crear otra clave.
  if [ -z "$(leer APP_PREVIOUS_KEYS)" ]; then
    cp -p .env ".env.antes-$(date +%Y%m%d%H%M%S)"
    poner APP_PREVIOUS_KEYS "$APP_KEY"
    poner APP_KEY "base64:$(php -r 'echo base64_encode(random_bytes(32));')"
  fi
  php artisan config:clear >/dev/null
  php artisan down >/dev/null; trap 'php artisan up >/dev/null' EXIT
  php artisan runia:reencrypt || { echo "No se pudo terminar. Tus datos siguen bien: no toques .env y repite este mismo comando."; exit 1; }
  poner APP_PREVIOUS_KEYS ""
  echo "Listo: tienes APP_KEY nueva. Reinicia php artisan serve y entra otra vez al panel."
  echo "Quedó una copia .env.antes-…; bórrala cuando compruebes que todo abre." ;;
variables)
  [ -f "$CLAVE" ] || { echo "No encuentro tu clave de firma en $CLAVE. Ejecuta: php artisan runia:keys"; exit 1; }
  cat > railway-variables.txt <<V
APP_NAME="Runia Control"
APP_ENV=production
APP_DEBUG=false
APP_KEY=$APP_KEY
APP_URL=https://\${{RAILWAY_PUBLIC_DOMAIN}}
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
LOG_CHANNEL=stderr
LOG_LEVEL=info
DB_CONNECTION=pgsql
DB_HOST=\${{Postgres.PGHOST}}
DB_PORT=\${{Postgres.PGPORT}}
DB_DATABASE=\${{Postgres.PGDATABASE}}
DB_USERNAME=\${{Postgres.PGUSER}}
DB_PASSWORD=\${{Postgres.PGPASSWORD}}
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_LIFETIME=30
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
RUNIA_LEASE_SECONDS=300
RUNIA_DOCS_ENABLED=false
RUNIA_TRUST_PROXY=true
RUNIA_SIGNING_KEY=$(tr -d '\r\n' < "$CLAVE")
V
  echo "Listo: railway-variables.txt. Pégalo en Railway > Variables > Raw Editor."
  echo "Contiene tus dos claves secretas: no lo compartas y bórralo después de pegarlo." ;;
panel)
  direccion "${2:-}"
  php -r '
    $u = parse_url($argv[1]); $q = fn($v) => "\"".addcslashes(rawurldecode($v), "\"\\$")."\"";
    if (!$u || empty($u["host"]) || empty($u["user"]) || empty($u["pass"])) { fwrite(STDERR, "La dirección de la base no es válida.\n"); exit(1); }
    echo "APP_NAME=\"Runia Control (nube)\"\nAPP_ENV=nube\nAPP_DEBUG=false\nAPP_KEY=", $argv[2], "\nAPP_URL=http://127.0.0.1:8000\nAPP_LOCALE=es\n",
      "LOG_CHANNEL=stack\nDB_CONNECTION=pgsql\nDB_HOST=", $u["host"], "\nDB_PORT=", $u["port"] ?? 5432, "\nDB_DATABASE=", $q(ltrim($u["path"] ?? "/railway", "/")),
      "\nDB_USERNAME=", $q($u["user"]), "\nDB_PASSWORD=", $q($u["pass"]), "\nDB_SSLMODE=require\nCACHE_STORE=database\nSESSION_DRIVER=database\nQUEUE_CONNECTION=database\n",
      "SESSION_SECURE_COOKIE=false\nRUNIA_DOCS_ENABLED=false\n", $argv[3] !== "" ? "RUNIA_SIGNING_KEY_PATH=".$argv[3]."\n" : "";
  ' "$2" "$APP_KEY" "$(leer RUNIA_SIGNING_KEY_PATH)" > .env.nube.tmp
  mv .env.nube.tmp .env.nube
  echo "Listo. Abre tu panel con los datos de la nube así:"
  echo "  php artisan serve --env=nube --port=8000" ;;
copiar)
  direccion "${2:-}"
  command -v pg_dump >/dev/null || { echo "Falta pg_dump: sudo apt install postgresql-client"; exit 1; }
  hay=$(psql "$2" -XAtc "select count(*) from information_schema.tables where table_schema='core'")
  [ "$hay" = 0 ] || { echo "Esa base ya tiene datos de Runia. No la toco."; exit 1; }
  echo "Copiando tu base local a Railway…"
  PGPASSWORD=$(leer DB_PASSWORD) pg_dump -h "$(leer DB_HOST)" -p "$(leer DB_PORT)" -U "$(leer DB_USERNAME)" \
    --no-owner --no-acl --exclude-table-data='public.sessions' --exclude-table-data='public.cache*' "$(leer DB_DATABASE)" \
    | grep -vE '^(SET transaction_timeout|\\(un)?restrict )' | psql "$2" -X -q -v ON_ERROR_STOP=1 --single-transaction > /dev/null
  psql "$2" -XAtc "select 'Copiados: '||(select count(*) from catalog.products)||' productos, '||(select count(*) from core.customers)||' clientes y '||(select count(*) from licensing.licenses)||' licencias.'" ;;
*) sed -n '2,6p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
