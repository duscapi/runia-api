# Apps y programas de escritorio: protocolo app v1

Para cualquier programa que trabaje días sin Internet o que no esté hecho en PHP. Clientes listos: `runia-sdk/clients` (JavaScript y Python). El protocolo de servidores (`INTEGRACION.md`) no cambia. SDK compatible: `runia` 1.0 para Dart.

## Registrar una app

En el panel: **Productos → Agregar producto → App de celular o programa de escritorio**. Los datos y el código para copiar están en **Conectar tu programa**. Desde la terminal es equivalente:

```bash
php artisan migrate
php artisan runia:app cajazo Cajazo --prefix=CAJA --trial-days=15 --offline-days=15 --devices=2
```

Crea el producto, su plan `prueba` y sus reglas. Se puede repetir para cambiar los días o los equipos: afecta a las pruebas nuevas. Los planes de pago se crean en el panel, modalidad **Local**.

Desde ese momento, las licencias de ese producto usan claves cortas (`CAJA-XXXX-XXXX-XXXX`) en ventas, rotación y transferencia. Los demás productos conservan `runia_lic_…`.

## Reglas

- La prueba empieza sola y crea el cliente. Se reconoce por equipo, correo y negocio; si alguno ya la usó, vuelve a la misma, con su mismo vencimiento.
- El correo y el negocio son declarados por la app, no comprobados: nunca abren una licencia pagada en otro equipo. Ahí se pide la clave (`needs_key`).
- Reinstalar en el mismo equipo recupera su licencia y reemplaza la instalación anterior.
- `licensing.app_marks` guarda huellas con clave, no correos. Se conservan aunque se borre el cliente.
- Renovar una licencia en el panel llega solo a la app en su siguiente consulta.
- Un equipo sin conexión no se entera de una suspensión hasta que vence su permiso (`offline-days`).

## Rutas

`POST /api/v1/app/trial`, `/activate` y `/check`. Todas llevan `product`, `client_id` (UUID), `public_key` (Ed25519 base64url), `device` (SHA-256 hex), `timestamp` y `signature`.

| Ruta | Además | Asunto que se firma |
|---|---|---|
| `trial` | `name`, `email`?, `business`?, `label`?, `used_seconds`? (lo que ya usó sin Internet; se descuenta) | SHA-256 de `email\nbusiness\nname` |
| `activate` | `key`, `email`?, `business`?, `label`? | SHA-256 de `email\nbusiness\nkey` |
| `check` | `installation_id` | `installation_id` |

`GET /api/v1/app/plans?product=cajazo` es pública y no se firma: devuelve los planes activos de modalidad Local en su última versión, sin la prueba, con precio, equipos y funciones. Archivar un plan lo quita de la lista.

Mensaje firmado, con LF y sin LF final:

```text
runia-app-v1
POST
/api/v1/app/<ruta>
<product>
<client_id>
<public_key>
<device>
<asunto>
<timestamp>
```

La respuesta es `{"lease": "<JWT EdDSA>"}` con `purpose=app`, `status` (`active`, `expired`, `suspended`), `trial`, `license_expires_at` y `exp`, que es el límite sin conexión. Los rechazos llevan `code` y `message`: `clock` (con `server_time`), `signature`, `product`, `key`, `expired`, `suspended`, `seats`, `needs_key`, `installation`.

## Descargas públicas

`GET /api/v1/app/releases?product=cajazo` devuelve la última versión de cada plataforma y el historial. `GET /api/v1/app/download?product=cajazo&platform=android` (o `windows`) entrega el archivo. Ninguna se firma.

Solo salen los productos con «Descarga pública» marcada en el panel, o escritos en `RUNIA_PUBLIC_DOWNLOADS` (códigos separados por comas), y solo archivos instalables: un APK, o un ZIP con el `.exe`. Un ZIP con código nunca se ofrece. Retirar un paquete en el panel lo quita de la descarga.

Para publicar: en el panel crea la versión, escribe las novedades en las notas y sube el archivo. Android usa el número tal cual (`1.45.2`); Windows lleva el final `-windows` (`1.45.2-windows`), porque el panel no repite números.

En Railway hace falta un volumen en `/app/storage/app/runia-artifacts`; sin él los archivos se pierden en cada despliegue y dejan de ofrecerse.
