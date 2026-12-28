# Recuperación de archivos de accesos para Control v2.2

Contiene seis archivos originales de v2.0 que no fueron sustituidos en v2.1 ni v2.2. No cambia el protocolo, .env, las claves, las contraseñas ni el frontend. Extraer en la raíz de runia-api conservando una copia de cualquier archivo personalizado.

1. php artisan config:clear
2. php artisan migrate:status
3. Si 2026_12_09_190000_create_device_sessions figura Pending, ejecutar php artisan migrate con el propietario de las tablas (en desarrollo, postgres).
4. Si figura Ran pero faltan tablas o columnas, NO borrar el registro de migración ni forzar la migración. Revisar el esquema y restaurar de forma segura.
5. php tools/check-crypto.php
6. php artisan runia:security-check

El rol de ejecución debe ser restringido; no cambiar a runia_app antes de ejecutar las migraciones pendientes y otorgar permisos. Verificar con PostgreSQL real.
