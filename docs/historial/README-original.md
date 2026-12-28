# Runia Control — Backend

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

No exponer `artisan serve` a Internet. Usa Nginx/PHP-FPM con raíz en `public/`, HTTPS, `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `RUNIA_DOCS_ENABLED=false`  y un APP_URL HTTPS. Restringe `/api/v1/admin/*` y `/sanctum/csrf-cookie` a tu VPN/IP en el proxy; sirve la SPA en el mismo origen, preserva Host, y configura correctamente los proxies de confianza; `/docs*` queda deshabilitado fuera de APP_ENV=local; deja `/api/v1/licensing/*` accesible a productos con su propia autenticación. En el despliegue inicial usa `php artisan migrate --force` y luego `php artisan config:cache`. Configura tareas de copia de seguridad y revisa límites de peticiones, proxies, permisos y logs. Añade MFA antes de exponer autenticación administrativa públicamente. No exponer PostgreSQL directamente a Internet.

## 6. Pruebas

Las pruebas de integración necesitan una base aislada llamada `runia_control_test` con el mismo usuario. Créala una vez:

```bash
sudo -u postgres createdb -O runia_control_user runia_control_test
php artisan config:clear
php artisan test
```

Nunca apuntes las pruebas a producción. Se incluyen pruebas de acceso anónimo, propietario único, inicio y cierre de sesión, rechazo de Bearer antiguo, expiración, cambio de contraseña y flujo de licencia, firma, límite, versiones y revocación. Laravel desactiva CSRF en tests HTTP internos; comprueba también CSRF en un servidor real siguiendo docs/AUTH_ANGULAR.md. En el entorno de entrega solo se pudo verificar sintaxis PHP y estructura; falta ejecutar las pruebas con PostgreSQL y Composer.

## 7. Alcance

- Tablas propias en `core`, `catalog`, `licensing`, `billing`, `distribution`, `security`; tablas Laravel/Sanctum en `public` para compatibilidad.
- Gestión de un solo propietario, no roles multiadministrador ni cuentas de clientes.
- Precios, planes y autorizaciones centralizados; planes por modalidad y versiones históricas.
- Venta inicial con descuento y cobro confirmado; renovaciones explícitas y suscripciones básicas. No pasarela de pago, facturación SUNAT ni renovación automática.
- Versiones de software como metadatos; no alojamiento o descarga de instaladores todavía.
- Emisión, validación y revocación de licencias; ejemplo de verificador PHP. No integración efectiva con restaurante ni SDK publicado.
- No se incluyen Angular, control de terminales en tiempo real, MFA, administración de infraestructura Cloud ni pruebas de carga. Una instalación Local modificada por el cliente no puede protegerse absolutamente.

## 8. Actualizar una instalación existente

Haz un respaldo del código y la base de datos. Conserva `.env` y `APP_KEY`, y conserva de forma segura la clave privada de firma actual si ya es válida y no está expuesta. Añade `SESSION_DRIVER=database`, `SESSION_LIFETIME=30`, `SESSION_ENCRYPT=true`, `SESSION_COOKIE=runia_control_session`, `SESSION_SAME_SITE=lax`, `SESSION_EXPIRE_ON_CLOSE=true`, `SESSION_SECURE_COOKIE=false` (solo local), `RUNIA_DOCS_ENABLED=true` (solo local); elimina cualquier SESSION_DOMAIN anterior incompatible. La nueva migración revoca los tokens administrativos heredados. Copia el nuevo proyecto a un directorio limpio, no encima del anterior (así no quedarán Vite, npm ni archivos residuales). Ejecuta `composer install`, `php artisan config:clear` y `php artisan migrate`. No vuelvas a crear el propietario si ya existe. El ZIP recibido contenía una clave privada de firma: si era real, considérala expuesta, genera una nueva en un entorno seguro y distribuye su nueva clave pública a todos los productos; las autorizaciones firmadas con la clave antigua dejarán de verificarse con la nueva. No se incluye esa clave en esta entrega.

## 9. Auditoría y cambios de la versión 1.2

- El ZIP recibido omitía archivos de raíz; se recuperaron del ZIP de la versión anterior. No se recuperaron credenciales ni claves privadas.
- Se añade una migración no destructiva para vincular instalaciones a claves Ed25519 y rechazar solicitudes reutilizadas. Las instalaciones anteriores sin clave deben revocarse y reactivarse. Las licencias, planes y pagos permanecen.
- Se añade cambio explícito de plan compatible, filtros de listados para Angular y contrato actualizado OpenAPI. Ver `docs/INTEGRACION.md`.
- Prueba independiente sin dependencias: `php tools/check-crypto.php`. La prueba de integración `php artisan test` utiliza **exclusivamente** una BD desechable `runia_control_test`, y limpia los esquemas propios de esa BD al comenzar. No utilizar una BD con información real bajo ese nombre.
- Para producción, configura cron: `* * * * * cd /ruta/runia && php artisan schedule:run >> /dev/null 2>&1` (usuario de servicio). Sin esto los nonces antiguos no se depurarán periódicamente.
- Se verificó sintaxis y criptografía en PHP 8.4 con sodium; no fue posible arrancar Laravel/PostgreSQL en el entorno de auditoría (Composer, extensiones y servidor ausentes; DNS externo no disponible). Los tests de integración quedan pendientes de ejecución real. No se certifica listo para producción.
