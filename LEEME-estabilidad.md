# TAVO — Estabilidad operativa y limpieza visual

Base: TAVO-sistema-completo-cuentas.zip de la última entrega. Contiene Angular y Laravel completos, con pagos parciales y la migración original conservada. No incluye SDK, secretos, .env real, node_modules, vendor o datos del restaurante.

## Actualización
1. Detén servidores, respalda ambos proyectos y PostgreSQL. Conserva `.env`, APP_KEY, `storage/app/private/` y el SDK existente. Descomprime el ZIP en una carpeta temporal, compara cambios locales, copia `laravel/tavo-api/` y `angular/tavo/` sobre los respectivos proyectos. Si Composer/SDK tienen cambios posteriores, conserva y reconcilia composer.json/lock de tu instalación.
2. Backend:
   ```sh
   cd /run/media/dub/projects/laravel/tavo-api
   composer install
   php artisan optimize:clear
   php artisan migrate:status
   php artisan migrate
   php artisan tavo:doctor
   php artisan route:list --path=api/v1/orders
   php artisan route:list --path=api/v1/cash
   php artisan serve --port=8000
   ```
   No uses migrate:fresh, db:wipe ni seed sobre una base con datos. Comprueba en migrate:status que `2026_12_10_180000_add_partial_payments` figure como Ran.
3. Frontend:
   ```sh
   cd /run/media/dub/projects/angular/tavo
   npm ci
   npm run build
   npm start -- --port=4200
   ```
4. Reverb opcional en desarrollo, en otra terminal de Laravel: `php artisan reverb:start --host=127.0.0.1 --port=8080 --debug`. No es requisito para abrir Caja ni registrar pedidos. La API utiliza cola sync y el frontend tiene sondeo de respaldo.

## Cambios
- Mesas: endpoint paginado de ocupación con pedidos activos de la sucursal, sin consultar cuatro estados por separado ni depender de la tabla de pagos para calcular ocupación. Un error de consulta no se interpreta como mesa libre. Conflictos 409 explícitos en apertura duplicada, transferencia a mesa ocupada y desactivación de mesa ocupada.
- Pedidos: listado independiente de la consulta de mesas; nombre de mesa incluido por API; conserva filtros y paginación; corrige páginas fuera de rango. En detalle, un error de Caja no oculta el pedido y bloquea el cobro. Una consulta fallida no habilita acciones de edición sobre un pedido desactualizado.
- Caja: diferencia caja cerrada de consulta fallida, evita conservar una sesión obsoleta; saldo calculado por PostgreSQL; acciones compactas, tabla de movimientos y acceso a historial. Se conserva el arqueo, cobros parciales, idempotencia y control de sucursal.
- Los endpoints que requieren pagos parciales informan 503 si falta la tabla de la migración. El comando doctor y readiness también verifican dicha tabla. Esta es una causa posible del error reportado, no confirmada en el equipo del usuario.
- Interfaz: se eliminan tarjetas de conteos genéricos y gráficos que agregaban solo filas de una página. Los indicadores financieros del dashboard se conservan. Paginación con rango visible. Búsqueda global en pedidos y catálogo; filtros de recursos genéricos siguen siendo locales por página.
- SDK: dependencia y configuración conservadas; no se ha integrado ni probado el protocolo real con Runia Control. No distribuir como versión protegida comercialmente.

## Pruebas en tu equipo
Con una cuenta de prueba: abrir Caja S/100, registrar ingreso S/20 y retiro S/10, verificar saldo S/110. Abrir mesa, añadir producto de S/60, enviar a cocina, pasar a preparación y listo, cobrar S/30 y comprobar que mesa sigue ocupada; cobrar S/30 y comprobar mesa libre y Caja S/170 si todo fue en efectivo. Cerrar con S/170. Revisar historial, paginación y permisos; repetir desde dos navegadores para comprobar conflictos. Verificar que una cuenta de otra empresa no pueda consultar estos datos.

## Si falla
Captura código HTTP y respuesta desde F12 > Red, peticiones /api/v1/orders, /api/v1/orders/active-tables o /api/v1/cash/current. Ejecuta `tail -n 100 storage/logs/laravel.log` sin compartir credenciales. 401: sesión; 403: permisos/sucursal; 409: conflicto operativo; 503 de actualización: migración pendiente. Un 500 requiere revisar el error concreto del servidor. No ocultes errores eliminando validaciones ni reinicializando la BD.

## Verificación local de esta entrega
Análisis sintáctico PHP (90 archivos) y TypeScript (100 archivos) realizado. OpenAPI actualizado y prueba de regresión de ocupación añadida. No se ejecutó la compilación Angular: falta una dependencia npm en caché (`zod-to-json-schema`). No se ejecutaron pruebas Laravel/PostgreSQL: no hay Composer ni pdo_pgsql en este entorno. No se verificó visualmente en navegador. No se garantiza que todos los errores reportados hayan desaparecido sin los resultados del equipo real.
