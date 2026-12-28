# Runia Control 1.3 — Flujo comercial

## Actualización no destructiva

Copia de seguridad de PostgreSQL y del `.env` (incluido `APP_KEY`), y de la clave Ed25519 de Runia. Extrae el backend actualizado en una carpeta limpia y conserva dichos secretos localmente, nunca en el ZIP ni en Git. Ejecuta `composer install`, `php artisan config:clear`, `php artisan migrate`. No uses `migrate:fresh`. Inicia `php artisan serve --host=127.0.0.1 --port=8000`.

La migración añade `billing.sales` y `licensing.licenses.activation_key_encrypted`. No modifica planes, pagos históricos, licencias existentes o credenciales de instalaciones. No crea ventas retroactivas. El SDK mantiene exactamente los contratos de `/licensing/activate` y `/licensing/validate`.

## Venta inicial

1. Cliente y producto activos, plan comercial publicado.
2. Precio de lista de la versión vigente. Aplica un descuento fijo o porcentual desde Angular; la API recibe el monto entero en unidades menores y exige motivo si es mayor que cero. La base calcula el total. El precio de lista no se modifica.
3. Elige pendiente o ya cobrado. Para pendiente solo existe la venta. Para cobrar, confirma la recepción de todo el monto e introduce la referencia del pago. Si el total es cero, usa una referencia como CORTESIA-001. Los pagos son registros manuales; el sistema no ejecuta transferencias.
4. En una única transacción se crean licencia, pago, suscripción si corresponde, y se marca pagada la venta. El bloqueo de venta evita una segunda emisión por reintento del mismo identificador. Mensual/anual vence un mes/año después del cobro, sin desbordamiento de fin de mes. Pago único sin vencimiento.
5. Consulta la venta, licencia y cobro desde el historial. Una venta pendiente puede cancelarse; una pagada no se cancela sin un futuro flujo de devolución.

Los descuentos solo aplican al cobro inicial. Por ahora no hay cupones reutilizables, cuotas, devolución, cobro automático, cálculo de IGV, facturación SUNAT ni renovación con cobro en una transacción. Renovar o cambiar de plan desde Licencias no crea un pago; para renovaciones se registra el cobro real y se extiende el vencimiento manualmente. Emisión manual sin cobro disponible como excepción (cortesía/prueba). No dupliques un pago generado desde Ventas.

## Claves recuperables

El listado solo muestra el final de la clave. La API sigue verificando SHA-256 como antes. Para recuperar nuevas claves, se guarda una copia cifrada/autenticada con el `APP_KEY` de Laravel. Solo una sesión propietaria con CSRF y contraseña correcta puede solicitar `POST /api/v1/admin/licenses/{id}/reveal-key`; limitado a cinco solicitudes por minuto, auditado, sin caché. No se revela una licencia revocada. La clave no se guarda en localStorage ni en listados.

Las claves anteriores almacenadas solo como hash no son recuperables: rota una vez la clave; la anterior ya no permite nuevas activaciones, las instalaciones existentes continúan autorizadas. Si se pierde APP_KEY, se debe restaurar de forma segura o rotar las claves afectadas. El cifrado reversible implica que quien obtenga la base y APP_KEY podría recuperar las claves. Protege ambos por separado. Conserva HTTPS y acceso privado al panel en producción.

## Pruebas manuales

- Plan S/ 799, 10% descuento => S/ 79.90, total S/ 719.10.
- Guarda pendiente; comprueba que no se generaron licencia ni pago.
- Confirma cobro con referencia; comprueba exactamente una licencia y un pago por S/ 719.10.
- Abre detalle de la venta y después licencia; consulta clave con contraseña incorrecta y correcta. Revisa auditoría.
- Publica un plan v2; el importe de la venta anterior sigue intacto. La nueva venta selecciona la versión más reciente.
- Crea una venta pendiente y cancélala. No debe emitir licencia.
- Crea venta mensual; comprueba vencimiento y suscripción.

Pruebas automatizadas añadidas a RuniaControlTest (requieren PostgreSQL aislado `runia_control_test` y Composer). No ejecutar contra la base real.
