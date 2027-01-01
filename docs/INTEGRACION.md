# Contrato de integración de productos — protocolo 2.1 (Control v2.0)

Runia Control decide planes, precios, funcionalidades, límites y vigencia. Cada backend Local o Cloud aplica estas reglas. El SDK todavía no está desarrollado: este contrato es su especificación de integración.

## Aprovisionamiento

1. Registra el producto y sus funcionalidades, un plan por modalidad y una versión. Emite la licencia para el cliente. La clave se entrega inicialmente en `activation_key`. El propietario puede consultarla de nuevo por un endpoint administrativo con contraseña; el SDK nunca usa ese endpoint. Precios se expresan en unidades menores de la moneda (150000 PEN = S/ 1500).
2. Distribuye la clave pública de Control por un canal confiable (`php artisan runia:keys`). No aceptes una clave de firma de Control suministrada por el cliente o descargada sin verificación.
3. El backend del producto genera y guarda fuera de su BD operativa un UUID `client_id` y un par Ed25519 propio. PHP: `sodium_crypto_sign_keypair()`, `sodium_crypto_sign_publickey()`, `sodium_crypto_sign_secretkey()`. Guarda la privada con permisos restringidos; nunca la envíes a Control ni al frontend.
4. **Cloud:** desde el panel de Control, Licencias → Gestionar → Autorizar instalación Cloud, introduce el `client_id` y la clave pública generados por el servidor del producto y confirma la contraseña del propietario. El endpoint privado `POST /api/v1/admin/licenses/{id}/cloud-ticket` recibe `client_id`, `public_key`, `password`; responde 201 con `id`, `activation_key` (prefijo `runia_cloud_` y 64 hex) y `expires_at`. Copia ese código una sola vez y úsalo como `activation_key`, en lugar de la clave permanente de licencia. No necesita otro encabezado ni secreto de entorno. Solo se permite un código pendiente por licencia; otro código lo sustituye. Dura 15 minutos y se vincula a licencia, identidad y clave pública. `POST /api/v1/admin/licenses/{id}/cloud-ticket/revoke` con contraseña cancela códigos pendientes. El código se consume atómicamente al activar; no se recupera después. La clave privada de la instalación no sale del servidor del producto.
5. POST `/api/v1/licensing/activate` por HTTPS:

```json
{"activation_key":"runia_lic_...","product":"restaurant","deployment":"local","client_id":"UUID","public_key":"clave Ed25519 base64url sin relleno, 43 caracteres","timestamp":1790000000,"nonce":"UUID nuevo","signature":"firma Ed25519 base64url sin relleno, 86 caracteres"}
```

La firma de activación usa este mensaje exacto, UTF-8, campos separados por LF, sin LF final:

```text
runia-activation-v1
POST
/api/v1/licensing/activate
<sha256 hexadecimal minúscula de activation_key>
<product>
<deployment>
<client_id en minúsculas>
<public_key base64url>
<timestamp decimal>
<nonce en minúsculas>
```

Firma con la privada de la instalación. El servidor exige posesión de la privada, ventana ±60 segundos y nonce nuevo (conservado 3 minutos). Para Cloud, usa el código individual `runia_cloud_...` como `activation_key` y firma su hash exactamente igual que en Local. No se acepta una clave permanente `runia_lic_...` para Cloud ni un código Cloud para Local. Los códigos se almacenan únicamente como hash; se revocan al sustituirlos, suspender/revocar la licencia o rotar su clave permanente. El servidor verifica vigencia, cupos y condiciones al activar. Las instalaciones Cloud ya activadas conservan sus credenciales; la validación debe adoptar el protocolo 2.1. No existe `RUNIA_CLOUD_PROVISIONING_KEY` ni `X-Runia-Cloud-Key` en este protocolo. La prueba no impide que quien roba la clave de activación registre su propio par; protege la integridad de la identidad y los replays.

Respuesta 201: `license_id`, `installation_id`, `installation_credential`, `lease`, `expires_at`, `token_type`. Persiste de forma segura la credencial y los identificadores. La activación consume un cupo; si la respuesta se pierde, repite la activación con la misma identidad y clave de instalación: devuelve 201 con la misma instalación y una credencial nueva, y la anterior deja de servir. `409` si el `client_id` existe con otra clave pública o se excede el cupo. Las instalaciones anteriores a 1.2 deben revocarse y reactivarse; las licencias no se borran.

## Validación exclusiva de una instancia de ejecución (runtime)

POST `/api/v1/licensing/validate`, Authorization: Bearer `installation_credential`. Body: `product`, `deployment`, `client_id`, `installation_id`, `runtime_id`, `runtime_public_key`, `runtime_signature`, `hardware_digest`, `timestamp`, `nonce`, `signature`. `runtime_id` es un UUID aleatorio nuevo por ejecución del servicio de producto (no por request PHP). Todos los workers de un mismo servidor deben compartir esa identidad mediante un coordinador local volátil, por ejemplo un daemon o almacenamiento de runtime local protegido que no forme parte de backups, y deben renovarla de forma coordinada. Generar además un par Ed25519 efímero de runtime; compartir su privada únicamente entre los workers del mismo runtime protegido, nunca persistirla en backups. No copiar esa identidad ni su clave con la instalación. Tras reiniciar, la autorización anterior bloquea a la nueva hasta 120 segundos después de su última renovación; luego el mismo equipo recupera su lugar solo. Reintentar con pausa. No permitir operar solo con la autorización de activación (`purpose=activation`).

Mensaje exacto UTF-8, LF entre campos y sin LF final (`DeviceProof::runtime`):

```text
runia-runtime-v2.1
POST
/api/v1/licensing/validate
<product>
<deployment>
<client_id minúsculas>
<installation_id minúsculas>
<runtime_id minúsculas>
<runtime_public_key base64url>
<hardware_digest SHA-256 hex minúsculas>
<timestamp decimal>
<nonce minúsculas>
```

Firma Ed25519 con la privada de instalación y la privada efímera de runtime sobre el mismo mensaje (`signature`, `runtime_signature`), base64url sin relleno. La identidad de runtime incluye UUID y clave pública; conocer el UUID no basta. Ventana ±60 s, nonce UUID nuevo por solicitud. Con `max_lease_seconds` (entero opcional, fuera de la firma; 172800 o más) Control entrega un lease de días (`RUNIA_OFFLINE_DAYS`, 7 por defecto) y basta validar una vez al día. Sin ese campo se valida cada 60 s (antes del vencimiento efectivo) y el lease de runtime dura por defecto 300 s. En ambos casos se acorta a la vigencia de licencia. El servidor bloquea otro runtime mientras el actual siga renovando. Solo avisa de posible duplicación si, después de ese intento, el runtime original continúa activo; un reinicio normal no genera aviso. Un clon que copie también las claves privadas de instalación y runtime activo sigue siendo un riesgo. Para minimizarlo, almacenar identidad fuera de copias, usar TPM cuando sea viable y proteger el servidor. No usar IP, MAC ni user-agent como identidad.

Verifica JWT con clave pública de Control fijada por configuración confiable, algoritmo EdDSA, propósito `runtime`, `iss`, `aud`, `sub`, `installation_id`, `client_id`, `installation_public_key`, `deployment`, `runtime_id`, `runtime_public_key`, `hardware_digest`, `iat`, `nbf`, `exp`, estado y límites `max_installations`, `max_devices`, `max_sessions`, `max_sessions_per_user`. `docs/LeaseVerifier.php` es un ejemplo, no un SDK completo. Una respuesta 401/403/409 debe bloquear el acceso correspondiente; sin conexión no permitir nuevas sesiones y al vencer los leases bloquear operaciones protegidas, sin borrar datos.

## Dispositivos y sesiones

El navegador/terminal genera UUID `device_id` y par Ed25519 propios, preferentemente privada no exportable; para un cliente nativo usar hardware seguro cuando exista. No confiar en un ID de cookie sin prueba. El backend del producto autentica al trabajador con su propio sistema, deriva `user_ref` estable, opaco y común a las instalaciones de esa licencia (no correo, nombre o identificador suministrado libremente por el navegador) y verifica la posesión de la clave de dispositivo. El backend no debe entregar la credencial de instalación ni firmar peticiones arbitrarias del navegador. La solicitud al centro lleva las tres firmas. No compartir la privada de dispositivo con el backend de producto. El SDK deberá coordinar la creación del mensaje canónico y la firma del navegador, vinculando el desafío al usuario autenticado y a la operación local; no aceptar sesiones de un tercero. Si el navegador no soporta Ed25519, requerir cliente compatible; no degradar a fingerprint.

Operaciones POST (prefijo `/api/v1/licensing/`):

| Ruta | Campos adicionales | Resultado |
|---|---|---|
| `devices/register` | `device_id`, `device_public_key`, `label` | 201 pendiente; 200 si ya existe (mismo ID y clave) |
| `sessions/open` | `device_id`, `device_public_key`, `session_id`, `user_ref` | 201 lease; 200 reintento con misma sesión vigente |
| `sessions/heartbeat` | mismos campos | 200 nuevo lease de sesión |
| `sessions/close` | mismos campos | 204; no renueva |

Todos incluyen los campos de validación de runtime, `signature` (instalación), `runtime_signature` (runtime) y `device_signature` (dispositivo). `session_id` es UUID nuevo al iniciar sesión; `user_ref` debe cumplir `[A-Za-z0-9_.:-]{1,128}`. `device_public_key` base64url Ed25519 (43 caracteres). Etiqueta para registro: UTF-8, sin espacios exteriores (normalizada igual que Laravel), máximo 150 caracteres. No se envían campos adicionales de otra acción. Mensaje exacto (`DeviceProof::message`):

```text
runia-device-v2
POST
/api/v1/licensing/<ruta exacta>
<product>
<deployment>
<client_id minúsculas>
<installation_id minúsculas>
<runtime_id minúsculas>
<runtime_public_key base64url>
<device_id minúsculas>
<device_public_key>
<session_id minúsculas, vacío en register>
<user_ref, vacío en register>
<sha256 hexadecimal de label; hash de cadena vacía en sesiones>
<timestamp decimal>
<nonce minúsculas>
```

Las tres firmas se calculan sobre los mismos bytes, no sobre JSON. La autorización de dispositivos se realiza desde el panel de Control. El cliente debe mostrar al propietario el UUID de dispositivo y los últimos 12 caracteres de su clave pública para verificar la identidad solicitada; la etiqueta por sí sola no prueba qué equipo es. Un dispositivo revocado no puede recuperar su autorización usando la misma identidad; un nuevo par requiere nueva aprobación. Se admite una sesión por dispositivo y los límites globales de la licencia se aplican también entre instalaciones. El límite de usuarios registrados y las sucursales siguen siendo responsabilidad de cada producto; el centro controla sesiones por usuario, no altas de cuentas. El SDK debe usar identificadores de usuarios estables y no permitir que el cliente los elija. El control central no reemplaza el login ni los roles del producto.

La sesión dura como máximo 120 s y nunca excede el runtime ni la licencia. Renovar cada 30 s, verificar `purpose=device_session`, `iss`, `aud`, `sub`, identidad de instalación/runtime/dispositivo/sesión/usuario, claves públicas de runtime y dispositivo y fechas (`docs/SessionLeaseVerifier.php`). La verificación de la sesión se suma a la verificación del runtime; ninguna sustituye a la otra. Comprobar ambas en el backend del producto antes de cada operación protegida. Nunca conceder acceso por un token de activación. En cada solicitud protegida, el producto debe verificar la posesión de la clave de dispositivo con una firma sobre un nonce de un solo uso vinculado a la solicitud, sesión y usuario, y no confiar solo en cookies copiables. El usuario debe seguir autenticado localmente, y la sesión del producto se debe vincular al dispositivo autorizado; un JWT de Control no es un token de login del usuario. Una revocación impide renovar inmediatamente; el lease ya firmado puede ser válido hasta 120 s, y la plaza queda reservada hasta ese vencimiento aunque se cierre antes. Tras expirar o cerrar una sesión, usar otro UUID para iniciar. Los leases y claves de instalación no se entregan a Angular del producto.

En Control, `access/devices` y `access/sessions` son exclusivamente endpoints administrativos. Se conservan los registros cerrados para auditoría. No se necesita un proceso adicional por instalación en Control; usar el Scheduler existente para notificaciones y limpieza de nonces. Límites API iniciales: validación 12/min por instalación y 600/min por IP; dispositivos/sesiones 1200/min por credencial y 3000/min por IP. Dimensionar según concurrencia y uso de NAT; no deshabilitar la limitación sin medir.

## Planes y operaciones comerciales

Las versiones publicadas son inmutables. Una licencia mantiene su versión hasta una acción explícita `POST /api/v1/admin/licenses/{id}/change-plan` (mismo producto, modalidad, moneda y ciclo de cobro). Si hay más instalaciones o dispositivos que el nuevo cupo, revoca excedentes primero. Si existen sesiones reservadas que exceden el nuevo cupo, espera su vencimiento antes de cambiar. Los planes históricos sin nuevos campos usan el límite numérico terminals (mínimo 1, máximo 10000) o 1 si no existe; sesiones por usuario: 1. Publicar una versión con los límites explícitos no cambia licencias existentes automáticamente. No cambia el vencimiento ni crea cobros automáticamente. Rotar la clave de activación requiere confirmar contraseña y no revoca instalaciones existentes; revócalas explícitamente. Una licencia suspendida, revocada o vencida no recibe nuevos leases. La venta inicial puede generar el pago y la licencia atómicamente tras confirmar el cobro. La renovación continúa siendo explícita y no genera cobro automático.

## Distribución privada y transferencia (2.1)

Cuando exista al menos un paquete publicado para el producto, las nuevas activaciones Local deben aportar `distribution_id` (UUID del manifiesto de distribución descargado, perteneciente a esa licencia). Añadir al mensaje de activación dos líneas: `runia-distribution-v1` y el UUID en minúsculas; sin LF final. El código de descarga no es clave de licencia. El instalador debe comprobar la firma del manifiesto con la clave pública de Control obtenida por un canal confiable, el producto, la licencia esperada y el SHA-256 de `software.zip` antes de instalar. Véase `docs/DistributionVerifier.php`. El TAR exterior contiene únicamente `software.zip` y `runia-manifest.jwt`. No hay descarga pública anónima: POST `/api/v1/distribution/download` con Authorization Bearer `runia_dl_...`; un uso y 30 minutos. Un código se consume al comenzar, no al completar la transferencia. Si falla, el propietario emite otro. No se aceptan paquetes retirados para nuevas activaciones. Las instalaciones ya activadas no se bloquean al retirar una versión.

El campo `hardware_digest` es obligatorio para validaciones 2.1 y está firmado por la instalación y el runtime. El primer runtime válido vincula el digest de forma persistente; posteriores cambios devuelven 409 y generan una notificación deduplicada. El SDK debe producir un digest estable, versionado y específico del producto a partir de identificadores locales estables, nunca enviar datos crudos, IP, MAC ni depender de un único identificador. En Cloud usar una identidad persistente del servidor o despliegue asignada por Runia. Esta comprobación no es atestación de hardware: un servidor modificado puede mentir. TPM y atestación requieren otro protocolo y soporte de plataforma. El verificador del lease exige el digest local esperado. No se permite fallback a runtime 2.0. Los endpoints de dispositivos siguen utilizando el formato 2.0 y requieren el runtime vigente.

Transferencia: el propietario revoca el equipo anterior desde el panel, se cierran dispositivos y sesiones, se cancelan códigos Cloud y de descarga pendientes, y en Local se rota la clave de activación. El cupo permanece ocupado hasta caducar el runtime anterior. Después se activa una instalación con UUID y claves nuevos. No copiar credenciales ni identidad de runtime. La clave nueva puede recuperarse desde Licencias. No se ha implementado aún rotación de credenciales de instalación in situ ni de la clave de firma central.

## Compatibilidad con Runia Control 2.2

La versión 2.2 conserva el contrato público 2.1 descrito arriba: ninguna firma ni endpoint de activación/validación/sesiones cambia. Añade únicamente `/api/v1/health` y operaciones privadas de seguridad del propietario. Para la rotación de firma central se dispone de preparación/activación explícitas; el SDK y el instalador deben confiar en ambas claves públicas durante el despliegue coordinado y rechazar las demás. No descargar una clave de firma sin autenticarla como sustituto de la clave pública fijada. Las transferencias de instalación siguen siendo el mecanismo autorizado de recuperación de credenciales. No activar la nueva clave central hasta completar la prueba de compatibilidad de todos los verificadores.
