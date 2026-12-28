# Verificación 2.2.4

## Ejecutadas en la revisión

- Sintaxis PHP: todos los archivos PHP de aplicación, rutas, configuración, base, pruebas, herramientas y verificadores.
- `php tools/check-crypto.php`: 47 aprobadas.
- `php tools/check-distribution.php`: 14 aprobadas.
- `php tools/check-totp.php`: 17 aprobadas.
- `php tools/check-key-storage.php`: 7 aprobadas (clave faltante, correcta, permisos públicos, permisos de grupo, ruta pública, enlace simbólico, clave inválida).
- `bash -n` para scripts shell.
- Comparación del ZIP original: 58 declaraciones de rutas conservadas en mismo orden, 15 migraciones idénticas, `composer.lock`, OpenAPI y archivos de protocolo/verificación públicos intactos.

## Pendientes en equipo local

Este entorno no tiene `vendor`, Composer, PostgreSQL ni PDO pgsql. No se ejecutaron PHPUnit/Feature, `composer audit`, pruebas de concurrencia HTTP ni despliegue real.

Crear una base PostgreSQL **aislada** `runia_control_test` (nunca la base real); ajustar credenciales de pruebas, permisos y host explícitos. `phpunit.xml` fuerza ese nombre y varios tests comprueban `current_database()` antes de refrescar. No ejecutar `migrate:fresh` sobre datos reales.

```bash
composer install
php artisan config:clear
bash tools/check-integration.sh
```

Pruebas manuales imprescindibles: login 2FA y `/me` 200 desde Angular, código incorrecto/repetido 422, logout, revocación, CSRF, vencimiento, pérdida de sesión, activaciones Local y Cloud, descargas, cupos simultáneos con solicitudes paralelas, transferencias, cambio de plan, restauración aislada de backups y validación real del SDK. Probar clave nueva antes de liberar software. Documentar estados HTTP y resultados sin compartir secretos.
