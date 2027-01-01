# Runia Control · Backend

Plataforma privada de Runia para administrar productos independientes, planes Local/Cloud, clientes, licencias, instalaciones, suscripciones, ventas, descuentos, pagos y versiones de software y auditoría. Base Laravel 13 + Sanctum de tu ZIP, con PostgreSQL. No hay registro público ni credenciales predeterminadas. Laravel es exclusivamente API REST JSON. No contiene login visual, Blade, Vite, npm ni Angular. Swagger UI local es documentación y herramienta de pruebas, no un panel de administración. La SPA Angular utiliza sesiones HttpOnly con CSRF.

## 1. Requisitos (Ubuntu)

PHP compatible con el `composer.lock`, Composer, PostgreSQL y extensiones PHP requeridas por Composer (incluyendo PDO PostgreSQL y sodium). Verifica `php -m`, `composer check-platform-reqs` tras instalar y `psql --version`. Si falta PDO PostgreSQL:

```bash
sudo apt install "php$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')-pgsql"
```

El controlador es `pgsql`, no `pssql`. La base de datos original SQLite de la plantilla no se usa ni se copia. Si tenías datos reales allí, expórtalos antes de sustituir el proyecto.

## 2. Crear base y usuario (solo si no existen)

```bash
sudo -u postgres psql
```

```sql
CREATE ROLE runia_control_user WITH LOGIN;
\password runia_control_user
CREATE DATABASE runia_control OWNER runia_control_user;
\q
```

Conserva tu .env anterior si ya existe, corrige `DB_CONNECTION=pgsql` y verifica base, usuario, contraseña y `APP_KEY`. No uses `migrate:fresh` sobre datos existentes. Haz copia de seguridad antes de aplicar migraciones.

## 3. Instalación

En el directorio extraído (backend):

```bash
composer install
[ -f .env ] || cp .env.example .env
# Edita DB_PASSWORD y demás valores según tu entorno.
nano .env
# Solo si APP_KEY está vacío; no rotar una clave existente:
php artisan key:generate
php artisan config:clear
php artisan migrate
php artisan runia:owner tu-correo@ejemplo.com
php artisan runia:keys
php artisan serve --host=127.0.0.1 --port=8000
```

En otra terminal, siempre:

```bash
php artisan schedule:work
```

Sin el planificador, `/api/v1/health` responde 503, no llegan notificaciones y no se limpian los registros temporales.

`runia:owner` solicita contraseña oculta y confirmación. Solo permite una cuenta propietaria. Para recuperar el acceso del propietario existente: `php artisan runia:owner tu-correo@ejemplo.com --reset`. Esto revoca sus tokens y sesiones de base de datos. La API administrativa no emite ni acepta Bearer tokens. La sesión de navegador tiene 30 minutos de inactividad por defecto y 8 horas de duración máxima. La migración de actualización revoca todos los tokens Sanctum anteriores; no afecta licencias ni credenciales de instalación. Protege el acceso SSH y PostgreSQL, pues quien los controle puede administrar la aplicación.

`runia:keys` genera una clave Ed25519 privada en `storage/app/private/runia-signing.key` y muestra únicamente la pública. Haz backup cifrado de la privada; no la publiques, no la incluyas en repositorios y configura permisos para el usuario del servidor web.

## 4. API y Swagger local

Abre http://127.0.0.1:8000/docs con `APP_ENV=local`, `RUNIA_DOCS_ENABLED=true` y el servidor escuchando en 127.0.0.1. La raíz `/` y `/api` devuelven JSON informativo, no redirigen a un login. `/docs/openapi.json` entrega OpenAPI. Swagger UI usa los archivos estáticos incluidos y no necesita instalar JavaScript ni Node.js. En producción `/docs` devuelve 404 intencionalmente.

1. En Swagger ejecuta `POST /admin/login` con el correo y contraseña de propietario. Swagger obtiene `/sanctum/csrf-cookie` y envía el encabezado `X-XSRF-TOKEN` automáticamente.
2. Ejecuta `GET /admin/me` y `GET /admin/dashboard`. No copies ningún token ni uses Authorize para el administrador: el navegador envía la cookie HttpOnly de sesión. El esquema OwnerSession en OpenAPI documenta la cookie, no se pega manualmente.
3. Cierra la sesión con `POST /admin/logout`. Para probar la API de productos usa Authorize únicamente con `InstallationToken` y sus credenciales de instalación.

### Contrato de autenticación para Angular

Utiliza rutas relativas desde la SPA: `GET /sanctum/csrf-cookie`, `POST /api/v1/admin/login`, `GET /api/v1/admin/me`, `POST /api/v1/admin/logout`. El login responde JSON `{ "user": { "id": 1, "name": "Runia Owner", "email": "..." }, "session": { "idle_timeout_minutes": 30, "absolute_timeout_seconds": 28800 } }`. La cookie HttpOnly de sesión no es accesible a JavaScript. Angular puede leer únicamente `XSRF-TOKEN` para copiarlo a `X-XSRF-TOKEN` en solicitudes de escritura. No guardar credenciales en localStorage ni sessionStorage. Un 401 significa que se necesita login; un 419 indica CSRF/sesión inválidos y un 403 indica falta de permisos. No reintentar escrituras automáticamente.

En desarrollo usa un proxy de Angular al backend. En producción sirve Angular y la API bajo el mismo origen mediante Nginx. Se evita CORS con credenciales. Ver `docs/AUTH_ANGULAR.md` para el contrato y ejemplo de proxy. No hay una interfaz de login en Laravel, ni registro público.

Orden para la primera licencia:

1. POST `/admin/customers` con `{"name":"Restaurante Demo"}`.
2. POST `/admin/products` con `{"name":"Mi restaurante","code":"restaurant"}`.
3. POST `/admin/features` dos veces, indicando `product_id`, `name`, `code` y `kind` (por ejemplo `pos`, `boolean`; `terminals`, `limit`).
4. POST `/admin/plans` con `product_id`, `code`, `name` y `deployment` (`local` o `cloud`).
5. POST `/admin/plans/{plan}/versions` con `{"price_minor":150000,"currency":"PEN","billing_cycle":"once","max_installations":1,"entitlements":{"pos":true,"terminals":5}}`.
6. POST `/admin/licenses` con `customer_id`, `plan_version_id` y, si corresponde, `expires_at` (ISO 8601). Esta emisión manual no genera cobro. Para ventas normales usa el módulo Ventas. Las nuevas claves pueden recuperarse con la contraseña del propietario.
7. Usa la API de licenciamiento desde el backend del producto. Ver `docs/INTEGRACION.md`.

Las versiones publicadas son inmutables a nivel de base de datos. Publicar una nueva versión no cambia automáticamente licencias antiguas. El archivo `docs/openapi.json` está documentado y puede regenerarse con `python3 docs/generate_openapi.py` (Python es opcional).

## 5. Producción

No exponer `artisan serve` a Internet. Usa Nginx/PHP-FPM con raíz en `public/`, HTTPS, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `RUNIA_DOCS_ENABLED=false`  y un APP_URL HTTPS. Restringe `/api/v1/admin/*` y `/sanctum/csrf-cookie` a tu VPN/IP en el proxy; sirve la SPA en el mismo origen, preserva Host, y configura correctamente los proxies de confianza; `/docs*` queda deshabilitado fuera de APP_ENV=local; deja `/api/v1/licensing/*` accesible a productos con su propia autenticación. En el despliegue inicial usa `php artisan migrate --force` y luego `php artisan config:cache`. Configura tareas de copia de seguridad y revisa límites de peticiones, proxies, permisos y logs. Activa MFA con `php artisan runia:mfa`. No exponer PostgreSQL directamente a Internet.

### Railway

Solo se sube esta carpeta (`runia-api`). Los SDK van dentro de cada app. Pasos completos: [docs/RAILWAY.md](docs/RAILWAY.md).

Variables del servicio `runia-api` (Variables > Raw Editor). `bash deploy/railway/preparar.sh variables` crea este mismo texto ya con tus dos claves:

```dotenv
# Aplicación
APP_NAME="Runia Control"
APP_ENV=production
APP_DEBUG=false
APP_KEY=                  # secreta: la de tu .env
APP_URL=https://${{RAILWAY_PUBLIC_DOMAIN}}
APP_LOCALE=es
APP_FALLBACK_LOCALE=es

# Registro
LOG_CHANNEL=stderr
LOG_LEVEL=info

# Base de datos: Railway llena estos valores
DB_CONNECTION=pgsql
DB_HOST=${{Postgres.PGHOST}}
DB_PORT=${{Postgres.PGPORT}}
DB_DATABASE=${{Postgres.PGDATABASE}}
DB_USERNAME=${{Postgres.PGUSER}}
DB_PASSWORD=${{Postgres.PGPASSWORD}}

# Sesiones, caché y archivos
CACHE_STORE=database
SESSION_DRIVER=database
SESSION_LIFETIME=30
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local

# Runia
RUNIA_LEASE_SECONDS=300
RUNIA_OFFLINE_DAYS=7
RUNIA_ACCOUNTS_URL=       # Supabase: entrar al plan con la cuenta
RUNIA_ACCOUNTS_KEY=       # clave pública anon, nunca la service_role
RUNIA_DOCS_ENABLED=false
RUNIA_TRUST_PROXY=true
RUNIA_SIGNING_KEY=        # secreta: contenido de runia-signing.key
```

No pongas `RUNIA_ADMIN_CIDRS`: vacío deja el panel cerrado desde Internet. `PORT` la pone Railway. Si `APP_KEY` se vio en un chat o en Git, cámbiala antes con `bash deploy/railway/preparar.sh clave`: vuelve a cifrar tus datos con la nueva.

## 6. Pruebas

La base `runia_control_test` se vacía en cada ejecución. Las pruebas de integración necesitan una base aislada llamada `runia_control_test` con el mismo usuario. Créala una vez:

```bash
sudo -u postgres createdb -O runia_control_user runia_control_test
php artisan config:clear
php artisan test
```

Nunca apuntes las pruebas a producción. Se incluyen pruebas de acceso anónimo, propietario único, inicio y cierre de sesión, rechazo de Bearer antiguo, expiración, cambio de contraseña y flujo de licencia, firma, límite, versiones y revocación. Laravel desactiva CSRF en tests HTTP internos; comprueba también CSRF en un servidor real siguiendo docs/AUTH_ANGULAR.md.

Todo junto (criptografía, distribución, MFA, claves e integración): `bash tools/check-integration.sh`.

## 7. Puertos cuando pruebas junto a TAVO

Runia y TAVO usan el 8000 por defecto. En la misma máquina arranca TAVO en el 8000 y Runia en el 8001:

```bash
php artisan serve --host=127.0.0.1 --port=8001
```

En ese caso cambia `8000` por `8001` en `proxy.conf.json` de la web de Runia.

## 8. Actualizar una instalación existente

Usa un directorio limpio: **nunca copies un proyecto encima de otro**. Conserva `.env`, `APP_KEY`, `storage/app/private/runia-signing.key` y `storage/app/runia-artifacts`. Respalda la base y ejecuta `composer install`, `php artisan config:clear` y `php artisan migrate`. No uses `migrate:fresh`, no vuelvas a crear el propietario y no generes otra clave de firma: los productos dejarían de reconocer a Control.

## 9. Documentación

- [Apps de celular](docs/INTEGRACION-APPS.md) (prueba automática, claves cortas y uso sin Internet; SDK `runia` para Dart)
- [Cuentas gratis y contratación desde el producto](docs/CUENTAS-GRATIS.md)
- [Integración de productos](docs/INTEGRACION.md) (protocolo 2.1; el SDK compatible es 1.0.0-rc.5 o superior)
- [Arquitectura](docs/ARQUITECTURA.md), [Seguridad](docs/SEGURIDAD.md), [Producción](docs/PRODUCCION.md), [Pruebas](docs/PRUEBAS.md), [Ventas](docs/VENTAS.md), [Angular](docs/AUTH_ANGULAR.md)
- [Reconstrucción de esta copia](docs/RECONSTRUCCION.md)
