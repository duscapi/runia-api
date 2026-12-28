# Runia Control 2.1 — distribución privada y protección de instalaciones

Parche incremental sobre la versión 2.0. Haz una copia de la base de datos, del proyecto y de las claves antes de actualizar. Conserva `.env`, `APP_KEY` y la clave Ed25519. No uses `migrate:fresh` ni vuelvas a ejecutar seeders.

## Actualización

1. Extrae el ZIP API sobre la raíz de Laravel. `php artisan config:clear`, `php artisan migrate`.
2. Si usas el rol de ejecución `runia_app`, ejecuta las migraciones con el propietario de las tablas. Luego ejecuta como administrador de PostgreSQL:

```sql
GRANT SELECT, INSERT, UPDATE ON distribution.artifacts, distribution.downloads TO runia_app;
```

El permiso de UPDATE existente sobre `licensing.installations` debe ser de tabla completa, o incluir las nuevas columnas. No concedas privilegios de superusuario al proceso de la aplicación.

3. `php tools/check-crypto.php`, `php tools/check-distribution.php`, `php artisan runia:security-check`.
4. Extrae el parche Angular sobre la versión 2.0. `ng serve` y `php artisan serve`; `php artisan schedule:work` en otra terminal. Sin nuevas dependencias ni secretos globales.

## Publicar y entregar

- En Versiones de software, registra producto y versión. Deja SHA-256 vacío para calcularlo durante la subida, o indica el hash esperado.
- En Distribución privada, publica un ZIP de hasta 100 MiB y confirma la contraseña del propietario. Se guarda como `storage/app/runia-artifacts/{release_id}.zip` con permisos 600; directorio 700. Nunca lo expongas por alias web, `storage:link` ni servidor de archivos. No se modifica ni extrae en Control.
- Para admitir archivos grandes, configura una vez el límite de subida de PHP y proxy: `upload_max_filesize=100M`, `post_max_size=110M`, y límite del proxy al menos 110 MiB. En desarrollo puedes ejecutar `php -d upload_max_filesize=100M -d post_max_size=110M artisan serve` si el proceso PHP hijo hereda estas opciones; comprueba el límite efectivo del servidor. Archivos pequeños funcionan con los límites existentes. No cambies la seguridad de `.env`.
- Los paquetes son inmutables. Crea una nueva versión para corregirlos. Retirar una versión revoca los códigos pendientes e impide nuevas descargas/activaciones de esa versión; no suspende las instalaciones ya activadas.
- Genera un código para una licencia Local vigente del mismo producto. Expira en 30 minutos, un solo uso; genera otro para invalidar el pendiente anterior del mismo producto/versión/licencia. El token se entrega por canal privado, no en URLs, logs ni historial de terminal. El cliente aún no tiene un portal.

```bash
bash tools/download-package.sh http://127.0.0.1:8000 paquete.tar
mkdir -m 700 paquete-verificado
tar -xf paquete.tar -C paquete-verificado
php tools/verify-package.php paquete-verificado CLAVE_PUBLICA_CONFIABLE CODIGO_PRODUCTO ID_LICENCIA
```

El script pide el código sin mostrarlo. En producción exige HTTPS; toma la clave pública y el ID de licencia por canal confiable, no del paquete recibido. No instales ni extraigas el ZIP interior si la verificación falla. El TAR incluye `software.zip` y `runia-manifest.jwt`. El manifiesto firmado contiene ID individual, ID de licencia (no nombre ni datos fiscales), versión, hash y tamaño. Si alguien quita la marca, puede perderse la trazabilidad. El estado "Consumido" significa que Control autorizó el inicio de la descarga, no que confirmó su finalización. Si la red se corta, solicita otro código; no hay reanudación por ahora. Para archivos grandes o múltiples servidores, revisar streaming, almacenamiento privado compartido y backups.

## Activación y transferencia

- Las nuevas activaciones Local del producto con paquetes publicados deben presentar un ID de distribución descargado para esa licencia; los productos sin paquetes publicados conservan la activación anterior. El SDK debe verificar el ZIP/manifiesto y firmar también el ID. Cloud conserva la autorización individual v1.9.
- Todas las validaciones de runtime, Local y Cloud, ahora requieren `hardware_digest` firmado (ver `docs/INTEGRACION.md`). Una instalación existente se vincula en su primera validación 2.1; no se elimina ni se invalida su credencial. Un digest distinto se rechaza y notifica. No se debe generar una huella diferente en cada arranque, ni incluir IP, MAC o datos de trabajadores. El SDK todavía no está construido: la huella aportada por el cliente no es atestación física, puede falsificarse si controla el software.
- Desde Instalaciones, abre el detalle y elige Transferir equipo. Confirma motivo y contraseña. Se revoca el equipo, sus dispositivos y sesiones, y se cancelan códigos pendientes de la licencia. Local: se genera nueva clave de activación, recuperable desde Licencias. Cloud: crea una autorización individual para el nuevo equipo. La plaza del anterior no se libera hasta que expire su último runtime. Se requiere un SDK nuevo conforme al protocolo 2.1 y una identidad de instalación nueva; no copiar claves de equipos. Las demás instalaciones activas de esa licencia no se revocan.
- Campana y auditoría: cambios de identidad, intentos de runtime duplicados, inicio de descargas y transferencias. Los eventos se sincronizan con el scheduler.

## Verificaciones y límites

`php tools/check-crypto.php`, `php tools/check-distribution.php`, `npm run test:listing`. Para pruebas Laravel usa exclusivamente PostgreSQL de pruebas `runia_control_test`, nunca la base `runia`. `php artisan test --filter=PrivateDistributionTest` y `php artisan test --filter=RuniaControlTest` con el usuario autorizado para crear tablas en la base de pruebas. Compila Angular con `npm run build` en tu máquina. Las pruebas integrales PostgreSQL y la compilación completa de Angular no se ejecutaron en el entorno de preparación.

No se ha integrado ionCube ni una solución TPM, no se ha desarrollado el SDK ni un cliente de actualización automática, portal de clientes o reanudación de descargas. Control no puede impedir por sí solo la copia física de archivos ni la modificación del software Local. No se garantiza detección de una imagen clonada junto con todas sus claves y la huella. La revocación impide renovar; los leases ya firmados pueden seguir siendo válidos hasta su vencimiento. Rotación de clave de firma central, recuperación automática de credenciales y atestación real son trabajos separados. No entregues proyectos Laravel en código fuente sin proteger y define las condiciones de no reventa con asesoría legal.
Respaldar PostgreSQL y el almacenamiento de paquetes junto a las claves. No borrar artefactos ni modificar archivos publicados manualmente. El paquete se verifica por SHA-256 antes de cada descarga. El código de descarga no otorga acceso al producto.
