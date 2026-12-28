# Runia Control 1.7 — Centro de notificaciones

Parche sobre API 1.6 con corrección de alertas 1.6.1. No contiene credenciales, archivos .env, claves, vendor ni seeders. Hacer copia de seguridad de BD y código; aplicar sobre el proyecto existente (no sustituir todo el directorio por el parche). Angular es un proyecto completo basado en 1.6.1, con el scroll oscuro conservado.

## Instalación

```bash
php artisan config:clear
php artisan migrate
php artisan runia:notifications-sync
php artisan serve
```

En otra terminal del backend, para desarrollo:

```bash
php artisan schedule:work
```

En producción, configurar un cron con el usuario de la aplicación, por ejemplo (ajustar ruta y binario PHP):

```cron
* * * * * cd /ruta/runia-api && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

No ejecutar migrate:fresh. No es necesario cargar seeders ni rotar claves. El scheduler conserva también la tarea previa de limpieza de nonces. El botón Actualizar ejecuta una comprobación bajo demanda, incluso sin scheduler. No usar varios cron duplicados.

## Comportamiento

- Las condiciones operativas se comprueban cada minuto; se guardan en security.notifications. Una alerta tiene identidad por tipo y registro; no duplica cada minuto. Leer no resuelve. Al desaparecer la condición se registra resolved_at; si reaparece, se reabre la misma alerta y se reinicia su lectura y archivo. No es un historial independiente de cada episodio de la misma alerta.
- Se comprueban licencias activas y clientes/productos activos, vencimientos (1, 7 o 30 días, un umbral seleccionado), ventas pendientes e instalaciones con licencia autorizada y sin validación reciente (15 minutos). Una instalación sin contacto no necesariamente está averiada ni prueba piratería.
- Se importan los eventos de auditoría de los últimos 30 días; una vez importados se conservan en la bandeja. Cada evento tiene una clave única basada en el ID de auditoría. No se copia el campo details ni secretos. El histórico de eventos anterior a 30 días permanece en auditoría y no se importa inicialmente.
- Se notifican activaciones rechazadas por instalación duplicada o límite alcanzado en licencias conocidas. Se registra a lo sumo una por licencia cada 15 minutos, fuera de la transacción rechazada. No se registran claves inválidas arbitrarias ni se hace detección automática de fraude. No cambia el contrato de respuesta de la API del SDK.
- Las preferencias silencian tipos para la bandeja y sus contadores (no eliminan registros). Cambiar el umbral de vencimiento puede hacer que la condición de alerta deje de cumplirse. Las alertas abiertas no se pueden archivar; los eventos y alertas resueltas sí. Solo hay una cuenta propietaria.
- Angular actualiza el contador cada 30 s mientras la pestaña está visible. Consultar automáticamente el resumen no prolonga el tiempo de inactividad del propietario; se mantienen el límite absoluto y CSRF. Una sesión antigua puede requerir iniciar sesión otra vez.
- El endpoint antiguo /admin/alerts se conserva por compatibilidad y está deprecado en Swagger. /alerts en Angular redirige a /notifications.
- No hay correo, SMS, push, WebSockets, Redis ni notificaciones para clientes. Las alertas no suspenden licencias por sí mismas.

## Pruebas

```bash
php artisan runia:notifications-sync
php artisan route:list --path=notifications
php tools/check-crypto.php
# Solo base de pruebas separada runia_control_test:
php artisan test --filter=NotificationCenterTest
```

Pruebas añadidas: rutas privadas, deduplicación, lectura independiente de resolución, archivo/restauración al reaparecer, preferencias, filtros, ausencia de detalles sensibles, rechazo de activación deduplicado y límite de inactividad. La ejecución de integración exige Composer, PDO PostgreSQL y base de pruebas configurada; no se ha ejecutado en el entorno de entrega. No utilizar la BD real para los tests.
