# Runia Control 1.6 — fichas y operación comercial

## Instalar sin perder datos

Requiere Runia Control API comercial v1.3 con el parche 1.4 (el parche 1.6 incluye también ListQuery y SalesController de 1.4). Haz una copia de los archivos y de PostgreSQL. Extrae este ZIP directamente en la raíz del proyecto Laravel. Mantén `.env`, `APP_KEY`, claves Ed25519 y los seeders. Compara antes los controladores si los modificaste manualmente.

```bash
php artisan config:clear
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

Nueva migración aditiva: `billing.renewals`. No se altera el contrato de activación/validación, las claves o las condiciones de planes publicados. No ejecutar `migrate:fresh` en la BD principal. No ejecutar los seeders para actualizar. Swagger sigue limitado al entorno local según la configuración existente.

Actualiza el frontend con el ZIP 1.6, conserva tu configuración del proxy si la cambiaste y ejecuta `npm install` y `ng serve` en Angular, puerto 4200.

## Prueba manual

1. Abre Clientes y pulsa el nombre de uno: verifica el resumen, ventas, cobros, licencias, suscripciones, renovaciones e instalaciones. Revisa que cada pestaña tenga solo los registros de ese cliente. Pulsa Editar datos o Nueva venta (cliente preseleccionado).
2. Abre Productos y pulsa el nombre: revisa sus planes, funcionalidades, versiones y actividad comercial. Nueva venta preselecciona el producto.
3. Ctrl + K (Cmd + K en macOS): busca por nombre o código; aparecen hasta cinco resultados por categoría. El formulario de nueva venta y los filtros de ventas consultan clientes mediante búsqueda remota, no descargan todos los clientes para el selector.
4. Reportes: selecciona 3, 6, 12 o 24 meses. Los cobros se agrupan por moneda y mes UTC, incluyendo el mes en curso. No convertir monedas ni sumar monedas distintas. Los pendientes son globales. Los descuentos corresponden a ventas pagadas creadas en el periodo (no a renovaciones).
5. Alertas: vencimientos y ventas pendientes consultados en vivo. Instalaciones sin validación reciente = habilitadas y sin contacto registrado en 15 min. No equivale necesariamente a desconexión real. No hay correos, notificaciones persistentes ni tareas programadas.
6. Licencias > Gestionar > Cobrar y renovar. Solo aparece para licencias activas recurrentes. La cotización usa el precio de la versión contratada. La API verifica cliente, producto y suscripción activos. Aplica descuento opcional, motivo y referencia de cobro, confirma solo si realmente recibiste el dinero. No es una pasarela de pagos.
7. La renovación conserva la misma licencia, clave y plan. Suma un mes o año desde el mayor entre vencimiento anterior y fecha de cobro. El vencimiento estimado puede diferir del definitivo si la licencia ya venció. Revisa historial Renovaciones y Cobros, y la fecha en Suscripciones. Las extensiones gratuitas permanecen disponibles como operación separada.
8. Ante un fallo de red después de confirmar, reintenta la misma operación con la misma referencia y los mismos datos; el UUID se conserva mientras el formulario siga abierto. Si ya cerraste la pantalla, comprueba el historial de cobros y renovaciones antes de registrar otra. Una cotización anterior se rechaza si cambió el plan o vencimiento. No se duplican referencias para una licencia.

## Verificación

```bash
php tools/check-crypto.php
# Opcional, BD desechable exclusivamente para pruebas (crear solo si no existe):
sudo -u postgres createdb -O postgres runia_control_test
php artisan test --filter=WorkspaceTest
```

Se comprobaron sintaxis PHP, transpilación TypeScript, OpenAPI, 15 pruebas de listados/exportación y 18 criptográficas. Las pruebas nuevas requieren Composer y PostgreSQL; el build Angular requiere sus dependencias npm. No se ejecutaron en el entorno de entrega.

## Alcance pendiente

Promociones reutilizables, pagos parciales, cotizaciones, cambios de plan con cobro de diferencia, notificaciones por correo, 2FA, revocación individual de sesiones, copias de seguridad gestionadas, modo oscuro y SDK. El motor de licenciamiento no se modifica; el futuro SDK puede seguir utilizando el contrato existente.
