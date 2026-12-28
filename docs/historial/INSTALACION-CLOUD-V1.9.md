# Runia Control 1.9 — Autorización Cloud individual

Aplicar sobre v1.8. El ZIP es un parche; conservar `.env`, APP_KEY, clave Ed25519, datos y archivos de versiones anteriores. Copia de seguridad antes de migrar. No ejecutar migrate:fresh ni seed.

- Elimina `RUNIA_CLOUD_PROVISIONING_KEY` de `.env`: ya no se lee. El encabezado anterior no concede autorización.
- Ejecuta `php artisan config:clear`, `php artisan migrate` y `php artisan runia:security-check`.
- Si el usuario de ejecución es `runia_app`, no elevarlo para migrar. Utiliza un rol propietario de las estructuras para ejecutar la migración. En desarrollo se puede usar `DB_USERNAME=postgres` y `DB_PASSWORD` temporalmente como variables de proceso (solicitar contraseña sin eco). Después, como propietario de la tabla, ejecutar `GRANT SELECT, INSERT, UPDATE ON licensing.cloud_tickets TO runia_app;` en la BD runia. No cambiar el usuario de ejecución en `.env`.
- Angular: sustituir los archivos del parche y reiniciar `ng serve` si es necesario. Sin dependencias nuevas.

## Uso
Licencias → Gestionar → Autorizar instalación Cloud. Introduce UUID y clave pública del servidor del producto; confirma contraseña. El código sustituye a la clave permanente en `activation_key` del endpoint existente de activación; el protocolo de firma no cambia, solo el valor firmado. Dura 15 minutos y no se puede reutilizar. Para recuperar una activación cuya respuesta se perdió, revocar esa instalación y emitir otro código. Un nuevo código reemplaza el pendiente de esa licencia. La cancelación del código no revoca instalaciones ya activadas. Los códigos quedan registrados como hash, con identidad, estado y vencimiento. La auditoría no guarda secretos.

## Producción
Mismo código y mismo esquema para local y producción. El SDK aún debe implementarse y el aprovisionador de servidores todavía no existe; el nuevo flujo es manual desde el panel. No hay que configurar un secreto global para Cloud. Sí hay que configurar una sola vez la infraestructura (HTTPS, APP_URL, APP_ENV=production, APP_DEBUG=false, SESSION_SECURE_COOKIE=true, redes administrativas permitidas mediante VPN/ACL, Swagger deshabilitado, usuario PostgreSQL restringido, cron del scheduler y copias de seguridad). No reutilizar credenciales de desarrollo expuestas. Preservar la clave de firma al migrar una misma instalación de Control; para un entorno de pruebas separado, usar su propia clave y configuración de confianza. No copiar el .env de desarrollo al servidor.

## Verificación
`php tools/check-crypto.php`; en base aislada `runia_control_test`, `php artisan test --filter=test_cloud_ticket_is_bound_single_use_expiring_and_revocable`. PHP lint y transpilación de TS ejecutados; no se dispone de vendor, node_modules ni servidor PostgreSQL en el entorno de generación, de modo que falta ejecutar pruebas de integración y compilación Angular real. No se certifica la seguridad de producción.
