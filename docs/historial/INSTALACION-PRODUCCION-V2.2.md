# Runia Control 2.2 — Seguridad operativa y despliegue

## Actualización de una instalación existente (desarrollo)

Aplicar sobre **2.1** (no es un instalador para reinstalar ni borrar el proyecto). Respaldar `.env`, PostgreSQL, `storage/app/private`, `storage/app/runia-artifacts` y cualquier ruta externa de firma. No sustituir `.env`, no ejecutar `key:generate`, `migrate:fresh` ni seeders. Si usas `runia_app`, la migración debe ejecutarse con el propietario de las tablas; conceder luego desde la cuenta administrativa:

```sql
GRANT USAGE ON SCHEMA security TO runia_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON security.owner_mfa, security.owner_recovery_codes, security.owner_sessions TO runia_app;
```

Con PostgreSQL disponible:

```bash
php artisan config:clear
php artisan migrate
php tools/check-totp.php
php tools/check-crypto.php
php tools/check-distribution.php
php artisan runia:mfa
php artisan runia:security-check
php artisan serve
# Otra terminal:
php artisan schedule:work
```

El comando 2FA imprime una semilla Base32 para introducir manualmente en una aplicación TOTP (SHA1, seis dígitos, 30 segundos). Usa el código de la aplicación para confirmar. Guarda diez códigos de recuperación de un solo uso fuera del servidor. Espera al siguiente código del autenticador si acabas de consumir el actual durante el alta. El código de recuperación reemplaza el TOTP, **no la contraseña**. El alta/reemplazo es deliberadamente por terminal confiable, no por una API que permitiría restablecer un segundo factor robado. `php artisan runia:mfa --reset` es recuperación autorizada por el administrador del servidor; invalida todos los códigos y sesiones anteriores. No grabar ni compartir la salida de este comando. Producción exige 2FA y no permite login si falta el alta; local permite no configurarlo. Al instalar el parche las sesiones antiguas deberán iniciar sesión de nuevo. Angular: aplicar parche y `ng serve`; acceso nuevo en Sistema → Seguridad de la cuenta. La revocación deniega la siguiente solicitud, no cancela una operación que ya se encontraba ejecutándose.

## Rotación de credenciales

- Contraseña de propietario: `php artisan runia:owner CORREO --reset` (terminal confiable; conserva 2FA y revoca sesiones). Si el autenticador se ha perdido, `php artisan runia:mfa --reset`. Si se perdió un código de recuperación, reemplazar el conjunto completo con MFA reset.
- Claves de activación: usar la acción existente del panel. No revoca por sí sola las instalaciones. Para pérdida de credencial o activación interrumpida, usar **Transferir instalación** de 2.1: revoca la instalación antigua, sesiones y dispositivos, rota la clave Local y espera el vencimiento de la plaza; luego activa con nueva identidad (Cloud: nuevo ticket). No hay renovación transparente in situ de un token de instalación; ese cambio requeriría una extensión coordinada con el SDK.
- `APP_KEY`: si fue expuesta, rotar; **no generar otra a ciegas**. Hacer backup cifrado, parar los procesos PHP-FPM y Scheduler tras `php artisan down`, conservar una copia de la antigua, generar nueva con `php artisan key:generate --show` en terminal privada. Establecer `APP_KEY` a la nueva y `APP_PREVIOUS_KEYS` a la antigua (lista de claves anteriores necesarias, si aplica). Ejecutar `php artisan config:clear`, `php artisan runia:reencrypt`. Se vuelven a cifrar las claves de activación y secretos TOTP dentro de una transacción, comprobando hashes y revocando sesiones. Si falla, conservar ambas claves e investigar; no eliminar la antigua. Tras éxito, retirar `APP_PREVIOUS_KEYS` del `.env` activo, limpiar caché y verificar `php artisan runia:security-check`, prueba de recuperación de clave de una licencia y login 2FA; restaurar servicio con `php artisan up` y reiniciar PHP/Scheduler. Laravel 13 soporta `APP_PREVIOUS_KEYS`. No usar la clave antigua expuesta como respaldo permanente en producción. Las copias históricas deben quedar cifradas y controladas. Si alguien ya obtuvo el secreto TOTP, cambiarlo también. La contraseña de PostgreSQL y la administrativa expuestas deben cambiarse por separado.
- Firma Ed25519: `php artisan runia:signing-rotate stage` prepara un nuevo par privado sin alterar la clave activa. Distribuir **las dos públicas** por canal confiable a todos los SDK e instaladores y probar validación de ambas (incluidos manifiestos antiguos). Tras backup, modo mantenimiento, parada de PHP/Scheduler y verificación completa, `php artisan runia:signing-rotate activate` exige confirmación explícita y reemplaza atómicamente la clave privada, conservando la pública anterior. Reiniciar y verificar. No activar todavía si el SDK solo reconoce una clave. En caso de compromiso, retirar la confianza anterior lo antes posible y reemitir manifiestos/paquetes afectados; el periodo de doble confianza no es apropiado indefinidamente. No se modificó el JWT ni el protocolo 2.1. El SDK es responsable del soporte de múltiples claves confiables y de su actualización autenticada.

## Copias cifradas

Instalar `age`, `pg_dump`, `pg_restore` y `tar`. Generar un par `age-keygen -o runia-backup-identity.txt` **en una estación de recuperación**, no en el servidor. Guardar de forma segura la identidad privada fuera del servidor. Enviar solo el destinatario público `age1...` a un archivo de texto externo al proyecto. Crear directorio de backups externo, modo 0700, accesible solo al usuario del servicio. Configurar:

```dotenv
RUNIA_BACKUP_DIR=/var/backups/runia-control
RUNIA_BACKUP_RECIPIENTS=/etc/runia-control/age-recipients.txt
```

`php artisan config:clear`, luego `php artisan runia:backup`. El Scheduler ejecuta la copia diariamente a las 03:00 (zona de la aplicación), si ambas variables están configuradas. El archivo `.tar.age` contiene dump lógico, `.env`, clave de firma y claves preparadas/históricas, ZIP privados y metadata. No incluye credenciales de migración del sistema operativo, certificados TLS, código fuente ni dependencias: conservar por separado configuración de infraestructura y versión del código. `pg_dump` da una instantánea consistente de PostgreSQL y los artefactos publicados son inmutables; para una copia previa a una rotación/despliegue parar escrituras y Scheduler. Los archivos temporales en claro se protegen con permisos privados y se eliminan al terminar; usar almacenamiento cifrado, suficiente espacio y revisar temporales tras una interrupción abrupta. No se borran automáticamente copias antiguas: definir retención y transferencia cifrada a almacenamiento externo para protegerse de pérdida del servidor/ransomware.

Restauración de prueba desde equipo autorizado con Python 3.11+, PostgreSQL cliente, age y servidor PostgreSQL **aislado** (no el de clientes): configurar PGHOST/PGPORT/PGUSER/PGPASSFILE y ejecutar `RUNIA_RESTORE_ISOLATED=YES bash deploy/restore-check.sh COPIA.tar.age IDENTIDAD_AGE`. Crea una BD temporal con nombre aleatorio, restaura y verifica tablas y hashes de archivos, luego la elimina. Usar únicamente archivos de backup propios y confiables: age cifra, pero no autentica identidad del remitente. No es un restaurador destructivo de producción. Para recuperación real: detener servicios, preparar DB nueva con rol migrador, restaurar dump con `--no-owner --no-acl`, conceder permisos, recuperar `.env` y clave de firma originales, copiar artefactos, validar hashes y ejecutar pruebas de cifrado/2FA, luego cambiar conexión y reactivar. Revocar sesiones anteriores al volver a operar; no restaurar sobre una BD en uso.

## Instalación nueva en Ubuntu / Debian con systemd

`deploy/install.sh` está diseñado para **un servidor dedicado, una instancia nueva**, Nginx + PHP-FPM 8.4+ + PostgreSQL local, HTTPS con certificado Let's Encrypt ya emitido y una IP/CIDR administrativa autorizada. No asume que el servidor actual del usuario tenga estas características. No sobrescribe instalaciones existentes ni importa datos del desarrollo. No abre automáticamente puertos ni instala VPN, DNS, certificados o paquetes del sistema. El instalador comprueba prerrequisitos y falla antes de modificar archivos si falta alguno; un fallo después de iniciar puede dejar una instalación incompleta para revisar, sin borrar datos automáticamente.

1. En el equipo de build, con la versión de PHP que tendrá producción, en Laravel ejecutar `composer install --no-dev --optimize-autoloader`, `composer audit --locked` y conservar código/vendor sin secretos. En Angular, Node compatible con `package.json`, `npm ci` con lockfile (o `npm install` para generarlo y conservarlo), `npm run build` y `npm audit`. Subir API y salida `dist/runia-control-web/browser`. No se requiere Node en el servidor.
2. Instalar previamente Nginx, PHP-FPM y extensiones del proyecto, PostgreSQL y clientes, age, rsync, openssl, certbot, Python 3.11+ si probar restauración local. Configurar DNS, TLS y firewall. El certificado debe existir en `/etc/letsencrypt/live/DOMINIO/`; asegurar renovación y reload de Nginx. Para acceso a panel, configurar VPN o IP administrativa estable.
3. Generar el destinatario público de backups (ver arriba). Desde la API:

```bash
sudo bash deploy/install.sh /ruta/api /ruta/dist/runia-control-web/browser
```

Solicita dominio, red administrativa, correo, destinatario age, contraseña del propietario y alta 2FA. Crea `/opt/runia-control`, roles de base de datos separados `runia_migrate` y `runia_app`, `.env` de producción con claves aleatorias, esquema, permisos, pool PHP-FPM, configuración Nginx y servicio systemd del Scheduler. Ejecuta comprobación de seguridad y primera copia cifrada. El servidor de aplicaciones no requiere Node. No copia el `.env` local ni genera datos demo. Para actualizar un despliegue existente se requiere respaldar, detener tráfico/procesos y copiar la nueva versión sin sobrescribir `.env` ni storage; `deploy/migrate.sh` es el procedimiento de migraciones para el layout creado por el instalador. No utilizar este script para instalar sobre una base de datos existente con clientes sin plan de migración.

**No se ha ejecutado el instalador sobre un VPS real.** Antes de usarlo comercialmente, probar en VM desechable con las mismas versiones de servidor y validar HTTPS, ACL y todos los endpoints. Si ya tienes datos locales que quieres migrar, usa restauración sobre una BD nueva con roles correctos, no ejecutar el instalador suponiendo que importará tus datos.

## Verificación operativa

- `GET /api/v1/health`: HTTP 200 si PostgreSQL, clave de firma y latido de Scheduler están disponibles; 503 si no. Solo devuelve status, no información privada. Puede tardar hasta el primer tick del Scheduler en dar 200. Configurar un monitor HTTPS externo (no incluido) con alertas y copia fuera del servidor. El chequeo no es una prueba completa de licenciamiento ni verifica capacidad, backups o almacenamiento por sí solo.
- `php artisan runia:security-check`: ahora verifica cifrado real de APP_KEY, estado 2FA, registro de sesiones y configuración de backup. El modo local clasifica requisitos de producción como LOCAL.
- `bash tools/check-integration.sh`: pruebas PHPUnit sobre base aislada `runia_control_test` (crearla explícitamente y configurar credenciales de prueba), pruebas criptográficas y auditoría Composer. **No utilizar datos de producción.**
- Angular: `npm run test:listing`, `npm run build`, `npm audit`. Workflows GitHub Actions opcionales en cada ZIP; si son monorepo ajustar working-directory. Ningún workflow fue ejecutado aquí.
- Probar una instalación Local y Cloud reales con SDK 2.1: activación, pérdida de respuesta, transferencia, cupos concurrentes, replay, hardware, revocación, distribución, renovación, caídas de red y manipulación del paquete. Probar backup y recuperación en servidor aislado. No considerar producción aprobada hasta tener resultados reales.

## Contrato SDK

El protocolo público de licenciamiento se mantiene exactamente en 2.1; solo se agrega health y endpoints privados de seguridad. `docs/INTEGRACION.md`, `docs/openapi.json` y las clases de firma/verificación son la referencia. El SDK `runia/sdk` rc.2 descrito en el otro chat estaba basado en 2.0: necesita adoptar `hardware_digest`, mensaje `runia-runtime-v2.1`, `distribution_id` cuando aplique y verificar los claims 2.1. Para la rotación de firma, admitir dos claves confiables durante una migración coordinada. No se modificó el código del SDK en este parche.

La protección Local no es absoluta con control del código y las claves por el cliente. TPM/atestación física requieren integración de plataforma y SDK; los hashes de hardware no son prueba de hardware real. No se debe anunciar protección infalible. Cloud y protección del código distribuido reducen exposición.
