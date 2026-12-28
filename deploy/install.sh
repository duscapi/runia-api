#!/usr/bin/env bash
# Fresh single-server deployment only. Preinstall packages and obtain TLS certificate first.
set -Eeuo pipefail
umask 077
[[ $EUID == 0 ]] || { echo 'Ejecuta con sudo.' >&2; exit 1; }
[[ $# == 2 ]] || { echo 'Uso: sudo bash deploy/install.sh /ruta/api /ruta/angular/dist/runia-control-web/browser'; exit 1; }
API=$(realpath "$1"); WEB=$(realpath "$2"); ROOT=/opt/runia-control; ETC=/etc/runia-control
[[ -f $API/artisan && -f $API/vendor/autoload.php && -f $API/deploy/grants.sql && -f $WEB/index.html ]] || { echo 'Se requieren Laravel con vendor de producción y Angular ya compilado.' >&2; exit 1; }
[[ ! -e $ROOT && ! -e $ETC && ! -e /etc/nginx/sites-available/runia-control && ! -e /etc/systemd/system/runia-scheduler.service ]] || { echo 'Instalación existente: no se sobrescribirá. Consulta actualización/migración.' >&2; exit 1; }
for c in php nginx psql pg_dump pg_restore age openssl rsync runuser systemctl; do command -v "$c" >/dev/null || { echo "Falta $c" >&2; exit 1; }; done
PHPV=$(php -r 'echo PHP_MAJOR_VERSION,".",PHP_MINOR_VERSION;'); PHPBIN=$(command -v php)
php -r 'foreach(["pdo_pgsql","sodium","openssl","mbstring","xml","curl","fileinfo","zip"] as $e)if(!extension_loaded($e)){fwrite(STDERR,"Falta extensión PHP $e\n");exit(1);} if(PHP_VERSION_ID<80401)exit(1);'
[[ -d /etc/php/$PHPV/fpm/pool.d && ! -e /etc/php/$PHPV/fpm/pool.d/runia-control.conf ]] || { echo 'PHP-FPM no disponible o pool ya existente.' >&2; exit 1; }
"$PHPBIN" -r 'require $argv[1]."/vendor/autoload.php";' "$API"
read -rp 'Dominio (DNS ya apuntado): ' DOMAIN
[[ $DOMAIN =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$ && $DOMAIN == *.* && $DOMAIN != *..* ]] || { echo 'Dominio inválido'; exit 1; }
read -rp 'CIDR/IP administrativa (VPN o IP fija; una red): ' CIDR
"$PHPBIN" -r '$p=explode("/",$argv[1]);if(count($p)>2||!filter_var($p[0],FILTER_VALIDATE_IP)||isset($p[1])&&(!ctype_digit($p[1])||(int)$p[1]<1||(int)$p[1]>(str_contains($p[0],":")?128:32)))exit(1);' "$CIDR"
read -rp 'Correo del propietario: ' OWNER
"$PHPBIN" -r 'if(!filter_var($argv[1],FILTER_VALIDATE_EMAIL))exit(1);' "$OWNER"
read -rp 'Destinatario PÚBLICO age (age1...; privada fuera del servidor): ' RECIPIENT
[[ $RECIPIENT =~ ^age1[0-9a-z]{58}$ ]] || { echo 'Destinatario age inválido'; exit 1; }
printf 'test' | age -r "$RECIPIENT" >/dev/null
CERT=/etc/letsencrypt/live/$DOMAIN/fullchain.pem; CERTKEY=/etc/letsencrypt/live/$DOMAIN/privkey.pem
[[ -r $CERT && -r $CERTKEY ]] || { echo "Falta certificado TLS para $DOMAIN. Obténlo con certbot antes de instalar."; exit 1; }
openssl x509 -in "$CERT" -noout -checkend 86400 -checkhost "$DOMAIN"
[[ $(runuser -u postgres -- psql -XAt -d postgres -c "SELECT count(*) FROM pg_roles WHERE rolname IN ('runia_app','runia_migrate')") == 0 && $(runuser -u postgres -- psql -XAt -d postgres -c "SELECT count(*) FROM pg_database WHERE datname='runia_control'") == 0 ]] || { echo 'Roles o base de datos existentes: no se tocarán.'; exit 1; }
read -rp 'Escribe INSTALAR para crear la nueva instancia: ' CONFIRM; [[ $CONFIRM == INSTALAR ]] || exit 1
trap 'echo "Instalación incompleta. No borres datos ni repitas automáticamente; revisa el paso fallido. Se conservarán los archivos creados." >&2' ERR
if ! id runia-control >/dev/null 2>&1; then useradd --system --user-group --home-dir "$ROOT" --shell /usr/sbin/nologin runia-control; fi
install -d -m 0750 -o root -g runia-control "$ROOT" "$ROOT/api"; install -d -m 0755 "$ROOT/web"
# Never deploy local environment, signing secrets, test data or build caches.
rsync -a --exclude='.env*' --exclude='.git' --exclude='storage/' --exclude='bootstrap/cache/*.php' --exclude='node_modules/' --exclude='tests/' "$API/" "$ROOT/api/"
rsync -a "$WEB/" "$ROOT/web/"
chown -R root:runia-control "$ROOT/api"; chmod -R u=rwX,g=rX,o= "$ROOT/api"; chown -R root:root "$ROOT/web"; chmod -R u=rwX,go=rX "$ROOT/web"
# Nginx worker must traverse ROOT and read the public directory, but not .env or private storage.
chmod 0755 "$ROOT" "$ROOT/api"; chmod -R a+rX "$ROOT/api/public"; chmod 0755 "$ROOT/api/public"
install -d -m 0750 -o runia-control -g runia-control "$ROOT/api/storage" "$ROOT/api/storage/app" "$ROOT/api/storage/framework" "$ROOT/api/storage/framework/cache" "$ROOT/api/storage/framework/cache/data" "$ROOT/api/storage/framework/views" "$ROOT/api/storage/framework/sessions" "$ROOT/api/storage/logs" "$ROOT/api/bootstrap/cache"
install -d -m 0700 -o runia-control -g runia-control "$ROOT/api/storage/app/private" "$ROOT/api/storage/app/runia-artifacts" /var/backups/runia-control
install -d -m 0750 -o root -g runia-control "$ETC"
APP_PASS=$(openssl rand -hex 32); MIG_PASS=$(openssl rand -hex 32); APP_KEY="base64:$(openssl rand -base64 32)"
runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d postgres <<SQL
CREATE ROLE runia_migrate LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD '$MIG_PASS';
CREATE ROLE runia_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD '$APP_PASS';
CREATE DATABASE runia_control OWNER runia_migrate;
REVOKE ALL ON DATABASE runia_control FROM PUBLIC;
GRANT CONNECT ON DATABASE runia_control TO runia_app;
SQL
cat > "$ROOT/api/.env" <<ENV
APP_NAME="Runia Control"
APP_ENV=production
APP_KEY=$APP_KEY
APP_DEBUG=false
APP_URL=https://$DOMAIN
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
LOG_CHANNEL=stack
LOG_LEVEL=info
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=runia_control
DB_USERNAME=runia_app
DB_PASSWORD=$APP_PASS
SESSION_DRIVER=database
SESSION_LIFETIME=30
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
SESSION_EXPIRE_ON_CLOSE=true
SESSION_COOKIE=runia_control_session
CACHE_STORE=database
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
RUNIA_DOCS_ENABLED=false
RUNIA_ADMIN_CIDRS=$CIDR
RUNIA_LEASE_SECONDS=300
RUNIA_BACKUP_DIR=/var/backups/runia-control
RUNIA_BACKUP_RECIPIENTS=$ETC/age-recipients.txt
RUNIA_SEED_DEMO=false
ENV
chown root:runia-control "$ROOT/api/.env"; chmod 0640 "$ROOT/api/.env"
printf 'DB_USERNAME=runia_migrate\nDB_PASSWORD=%s\n' "$MIG_PASS" > "$ETC/migration.env"; chmod 0600 "$ETC/migration.env"
printf '%s\n' "$RECIPIENT" > "$ETC/age-recipients.txt"; chown root:runia-control "$ETC/age-recipients.txt"; chmod 0640 "$ETC/age-recipients.txt"
cd "$ROOT/api"
runuser -u runia-control -- env DB_USERNAME=runia_migrate DB_PASSWORD="$MIG_PASS" "$PHPBIN" artisan migrate --force
runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 -d runia_control < "$ROOT/api/deploy/grants.sql"
unset APP_PASS MIG_PASS APP_KEY
runuser -u runia-control -- "$PHPBIN" artisan runia:keys
runuser -u runia-control -- "$PHPBIN" artisan runia:owner "$OWNER"
runuser -u runia-control -- "$PHPBIN" artisan runia:mfa
runuser -u runia-control -- "$PHPBIN" artisan config:cache
runuser -u runia-control -- "$PHPBIN" artisan runia:security-check
cat > "/etc/php/$PHPV/fpm/pool.d/runia-control.conf" <<POOL
[runia-control]
user = runia-control
group = runia-control
listen = /run/php/runia-control.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
clear_env = yes
php_admin_flag[display_errors] = off
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 110M
php_admin_value[max_execution_time] = 180
POOL
# TLS termination at Nginx; admin and SPA are private, API licensing/distribution public.
cat > /etc/nginx/sites-available/runia-control <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    return 301 https://$DOMAIN\$request_uri;
}
server {
    listen 443 ssl;
    server_name $DOMAIN;
    ssl_certificate $CERT;
    ssl_certificate_key $CERTKEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    root $ROOT/web;
    index index.html;
    client_max_body_size 110m;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy no-referrer always;
    add_header Strict-Transport-Security "max-age=31536000" always;
    location ~ ^/(api/v1/admin(?:/|\$)|sanctum/csrf-cookie\$) {
        allow $CIDR;
        deny all;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $ROOT/api/public/index.php;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/runia-control.sock;
        fastcgi_read_timeout 180s;
    }
    location ~ ^/api/v1/(licensing/(activate|validate|devices/register|sessions/(open|heartbeat|close))|distribution/download|health)\$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $ROOT/api/public/index.php;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/php/runia-control.sock;
        fastcgi_read_timeout 180s;
        fastcgi_buffering off;
    }
    location ~ ^/(api|sanctum|docs|swagger-ui|up)(/|\$) { return 404; }
    location ~ /\. { deny all; }
    location ~ \.php(?:/|\$) { return 404; }
    location / {
        allow $CIDR;
        deny all;
        try_files \$uri \$uri/ /index.html;
    }
}
NGINX
ln -s /etc/nginx/sites-available/runia-control /etc/nginx/sites-enabled/runia-control
cat > /etc/systemd/system/runia-scheduler.service <<UNIT
[Unit]
Description=Runia Control scheduler
After=network.target postgresql.service
[Service]
User=runia-control
Group=runia-control
WorkingDirectory=$ROOT/api
ExecStart=$PHPBIN artisan schedule:work
Restart=always
RestartSec=5
UMask=0077
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=$ROOT/api/storage $ROOT/api/bootstrap/cache /var/backups/runia-control
[Install]
WantedBy=multi-user.target
UNIT
nginx -t
systemctl daemon-reload
systemctl restart "php$PHPV-fpm"
systemctl reload nginx
systemctl enable --now runia-scheduler.service
runuser -u runia-control -- "$PHPBIN" artisan runia:backup
printf '\nInstalación finalizada. Verifica https://%s/api/v1/health, login 2FA desde la red autorizada y restauración de backup.\n' "$DOMAIN"
