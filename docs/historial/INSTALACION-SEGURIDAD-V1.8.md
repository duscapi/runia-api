# Runia Control v1.8 — actualización de seguridad

Este parche requiere Runia Control API v1.7, con sus migraciones anteriores. Incluye cambios en API y en el contrato de activación del futuro SDK. No es una instalación desde cero. La aplicación Angular v1.8 debe instalarse junto a este parche (rotar una clave ahora requiere contraseña).

## Actualizar en desarrollo

1. Detener Laravel, Angular y `schedule:work`. Copiar la base de datos y guardar la versión anterior del código. Conservar `.env`, `APP_KEY`, clave de firma y seeders propios. No incluir secretos en repositorios o ZIP.
2. Extraer el ZIP de Laravel sobre la raíz del backend. Si se editaron los mismos archivos, comparar antes de reemplazar. No sobrescribe `.env`, composer.lock, seeders ni migraciones previas.
3. Ejecutar:

```bash
php artisan config:clear
php artisan migrate
php artisan route:list --path=api/v1
php tools/check-crypto.php
php artisan serve --host=127.0.0.1 --port=8000
```

Se añade `licensing.activation_nonces`. No se borran datos ni se regeneran claves. No usar `migrate:fresh`. En otra terminal: `php artisan schedule:work`.

Para Angular, conservar la configuración personalizada si existe, copiar el proyecto v1.8 e instalar con `npm install`; `ng serve` (usar localhost y el proxy al puerto 8000). No se añade ninguna dependencia. Volver a iniciar sesión si es necesario. Rotar una licencia desde Angular requiere contraseña y no invalida instalaciones ya activadas.

## Variables nuevas (añadir solo si procede)

```dotenv
# En desarrollo: no limitar adicionalmente la red. En producción: obligatorio.
RUNIA_ADMIN_CIDRS=
# Vacío: nuevas activaciones Cloud deshabilitadas. Local sigue funcionando.
RUNIA_CLOUD_PROVISIONING_KEY=
```

En producción `RUNIA_ADMIN_CIDRS` debe contener IPs o CIDR **reales y específicos** de la VPN o del origen autorizado, separados por coma. No usar rangos universales ni la dirección de un proxy público como bypass. Si se usa proxy, configurar correctamente IP cliente y proxies confiables, y probar desde una red externa. Sin una lista válida, el login, las operaciones administrativas y la cookie CSRF devuelven 403 en producción. La API pública de productos no queda sujeta a este filtro. Preferiblemente restringir también el frontend y las rutas administrativas en Nginx/VPN.

Para activar Cloud, generar un secreto aleatorio de 32 bytes en una terminal privada (`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`) y guardar el valor como `RUNIA_CLOUD_PROVISIONING_KEY` tanto en Control como en el aprovisionador confiable de Runia. No introducirlo en Angular, en un SDK distribuido a clientes, en un instalador Local, en ejemplos públicos ni en logs. Las instalaciones Cloud anteriores pueden validar con sus credenciales existentes; solo la nueva activación usa este secreto.

## Pruebas

- `php tools/check-crypto.php` (26 comprobaciones independientes).
- `npm run test:listing` en Angular (17 comprobaciones de listados/CSV y transpilación).
- `npm run build` para verificar Angular y sus plantillas con las dependencias instaladas.
- Para Laravel, crear una BD **desechable** separada llamada `runia_control_test` con el propietario/rol de desarrollo que ya uses. Ejemplo solo si usas postgres local: `sudo -u postgres createdb -O postgres runia_control_test`. No usar `runia` ni una BD con datos reales. `php artisan test` verifica también activaciones y seguridad. Las pruebas de Laravel no sustituyen la comprobación CSRF HTTP real (el framework normalmente deshabilita CSRF durante tests).
- Con el backend en ejecución, comprobar `GET /api/v1/admin/me` sin sesión (401), y una escritura administrativa sin cookie/CSRF (419 en la configuración local normal); probar login legítimo desde Angular. Después comprobar rotación sin contraseña (422), contraseña incorrecta (422), rotación correcta y revelación. Probar ventas/cobros de demostración, nunca registros reales. Con Cloud vacío se rechaza una activación Cloud válida; con secreto correcto y prueba firmada se admite. El protocolo exacto está en `docs/INTEGRACION.md`.
- Auditar las dependencias instaladas con `composer audit --locked` y `npm audit` desde cada proyecto (npm necesita el lock generado por npm install). Revisar y probar actualizaciones; no ejecutar `npm audit fix --force` sin revisar compatibilidad.

## Antes de producción

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://TU_HOST_REAL
RUNIA_DOCS_ENABLED=false
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
SESSION_LIFETIME=30
SESSION_EXPIRE_ON_CLOSE=true
CACHE_STORE=database
# RUNIA_ADMIN_CIDRS: IP/CIDR privado real, obligatorio.
```

No definir SESSION_DOMAIN con un dominio compartido entre productos. Laravel API y Angular deberán operar en el mismo origen para las cookies CSRF, o se deberá configurar y revisar expresamente otro modelo de autenticación. No usar `ng serve` ni `artisan serve` en producción. Usar HTTPS real, Nginx/Apache con PHP-FPM, y document root **public/** para Laravel; nunca exponer la raíz del proyecto. Restringir las rutas `/api/v1/admin/*`, `/sanctum/csrf-cookie` y el panel a una VPN/red autorizada también en la infraestructura. Publicar únicamente las rutas de producto necesarias. No permitir que headers de proxy proporcionados por clientes controlen la IP autenticada. Configurar límite de tamaño de petición, timeouts, backups cifrados y monitorización. No servir los assets Swagger en producción si no se usan. Aplicar CSP probada en el host Angular; probar el build con CSP antes de imponerla, ya que puede tener estilos insertados.

Usar un rol PostgreSQL dedicado sin SUPERUSER, CREATEROLE, CREATEDB, REPLICATION ni BYPASSRLS. Preferir un rol de migración distinto del rol de ejecución; revisar permisos de tablas/vistas/secuencias y limitar UPDATE/DELETE de auditoría. Si estás usando `postgres` en desarrollo, no lo lleves a producción. Proteger las claves en archivos fuera de public/ con permisos 0600 y propietario adecuado a PHP-FPM. Proteger también APP_KEY (permite descifrar las claves de activación guardadas); no regenerarla a ciegas. Si alguna clave real ya se compartió en un ZIP, tratarla como expuesta y preparar una rotación antes de distribuir el SDK. No borrar claves activas de clientes sin una estrategia de transición.

Ejecutar `php artisan runia:security-check` en el entorno de producción antes de desplegar. Es una comprobación de configuración, no un escáner de vulnerabilidades ni verificación del perímetro. En local indicará que no está preparado para producción, intencionalmente. Programar `php artisan schedule:run` cada minuto en cron/systemd. No registrar cuerpos de peticiones ni headers de autorización/Cloud en el proxy, APM o logs.

Pendientes obligatorios antes de exposición pública: ejecutar la integración real con PostgreSQL, probar la red y TLS desde fuera, auditar dependencias, implementar 2FA fiable y plan de rotación de claves de firma/credenciales, validar restauración de copias y hacer pruebas de extremo a extremo con el SDK. Véase `docs/AUDITORIA-SEGURIDAD-V1.8.md`.
