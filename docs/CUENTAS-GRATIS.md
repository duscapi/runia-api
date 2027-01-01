# Cuentas gratis y contratación desde el producto

El cliente abre su cuenta desde el programa, usa lo básico y, cuando quiere más, pide un plan. El propietario registra el pago y la misma cuenta mejora.

## Preparar

En el panel: **Productos y precios → producto → Agregar plan → Cuenta gratis**. Puede haber dos por producto: una para el programa instalado en el equipo del cliente y otra para su versión web («En la nube»), sin precio ni vencimiento. Cada una mejora solo a planes de su misma modalidad. Si se deja de vender, nadie más puede registrarse y quienes ya la tienen siguen igual.

`RUNIA_SIGNUP_DAILY` (50 por defecto) limita las cuentas nuevas por día. `0` las cierra.

## Protocolo

Todas son `POST`, JSON y firmadas con Ed25519. Las líneas del mensaje se unen con `\n`.

- `/api/v1/licensing/signup`: `product, deployment, client_id, public_key, name, tax_id, email, timestamp, nonce, signature`. Mensaje: `runia-signup-v1`, `POST`, ruta, `product`, `deployment`, `client_id`, `public_key`, `sha256(name)`, `tax_id`, `sha256(email)`, `timestamp`, `nonce`. Responde como `activate`. Repetirlo con la misma instalación y RUC devuelve la misma cuenta con una credencial nueva. `tax_id` admite de 8 a 20 letras, números o guiones. Un RUC con cuenta en ese producto responde 409; si es cliente de otro producto, se abre la cuenta nueva sobre el mismo cliente solo cuando el correo coincide.
- `/api/v1/licensing/plans` y `/plan-request`: los campos y la credencial de `validate`, sin `hardware_digest`; la segunda agrega `plan_version_id`. Mensaje: `runia-account-v1`, `POST`, ruta, `product`, `deployment`, `client_id`, `installation_id`, `runtime_id`, `runtime_public_key`, `plan_version_id` (vacío en `plans`), `timestamp`, `nonce`; lo firman la instalación y el runtime.

`plan-request` solo deja una venta pendiente: nunca concede nada. El plan cambia cuando el propietario registra el pago, con la misma licencia y sin clave nueva. Pedir otro plan reemplaza el pedido anterior.

## Límites

Runia no comprueba que el RUC sea de quien se registra. Revisa las cuentas nuevas en Clientes. Si un plan contratado vence, el programa se bloquea hasta cobrar la renovación; no vuelve solo a la cuenta gratis.
