# Auditoría de Runia Control 1.2

## Hallazgos corregidos

- El archivo recibido `runia(2).zip` omitía `artisan`, `composer.json`, `composer.lock`, `phpunit.xml`, `.env.example` y `.gitignore`. Se recuperaron de la entrega anterior, sin reemplazar controladores por versiones antiguas. Se retiraron cachés compiladas.
- Las validaciones de instalaciones solo requerían un secreto Bearer y UUID; ahora se exige firma Ed25519 por instalación, identidad y modalidad, ventana temporal y nonce único. Se conserva la compatibilidad de datos de licencias, pero las instalaciones heredadas deben revocarse y reactivarse.
- No existía una operación explícita de cambio de plan; ahora se puede cambiar a una versión compatible de forma auditada sin alterar el historial de versiones ni el vencimiento. No hay prorrateo ni cambio de ciclo/moneda.
- Las listas administrativas no filtraban por relaciones; ahora tienen filtros documentados. OpenAPI contiene esquemas de respuesta para listados, entidades y dashboard.
- Se añadió limpieza explícita de esquemas propios en la BD de pruebas, protegida por verificación del nombre de BD efectiva y entorno de testing.

## Comprobaciones ejecutadas realmente

- `php -l`: 46 archivos PHP sin errores de sintaxis.
- `php tools/check-crypto.php`: 18 verificaciones aprobadas con PHP 8.4 y sodium. Incluyen firma, integridad, identidad, modalidad, clave errónea, vencimiento, tiempos futuros y permisos inválidos.
- `node --check public/swagger-ui/runia-init.js`: correcto (solo verificación del JavaScript estático, no dependencia de ejecución del backend).
- Generación y parseo de JSON OpenAPI: 45 operaciones.
- No se ejecutó Composer, Laravel HTTP, migraciones ni PostgreSQL. No hay servidor ni PDO PostgreSQL disponibles, ni resolución DNS para instalar dependencias. Las pruebas Laravel incluidas se ampliaron, pero aún no se ejecutaron.

## Criterio de avance a Angular

1. `composer install` y `composer check-platform-reqs` correctos.
2. `php artisan migrate` correcto en la BD real respaldada.
3. `php artisan test` correcto en una BD desechable `runia_control_test`.
4. Prueba Swagger real: `/admin/me` 401 antes de login; login correcto; `/admin/me` 200; logout; `/admin/me` 401. Verificar 419 al intentar escritura sin CSRF según `docs/AUTH_ANGULAR.md`.
5. Verificar flujo completo en pruebas: alta cliente/producto/plan, publicación, emisión, activación, validación firmada, límite, cambio de plan, suspensión y revocación.

Angular puede empezar con el contrato, pero no se debe considerar el backend validado hasta completar estos puntos. El SDK no forma parte de esta entrega.

## Pendiente antes de producción

MFA o acceso administrativo exclusivo por VPN, HTTPS y cookies Secure, pruebas de concurrencia/carga, copias de seguridad restaurables, monitoreo de disponibilidad y cron de limpieza de nonces. El control efectivo de terminales y otros recursos operativos corresponde al producto y su integración con el SDK. No se incluye una protección absoluta contra copia de una instalación completa ni modificación de código local. Los pagos son manuales y las versiones de software son metadatos, no un servicio de distribución de binarios. No se ha integrado SUNAT.
