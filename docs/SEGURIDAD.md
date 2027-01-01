# Auditoría estática de seguridad · Runia Control API 2.2.4

**Alcance:** ZIP `runia-api.zip` recibido, PHP/configuración/rutas/migraciones, scripts y documentación. No se inspeccionó un servidor real, no hubo prueba de penetración, y no se verificó el estado de vulnerabilidades de todas las dependencias. Las severidades son estimaciones contextualizadas, no CVSS. No se afirma explotación.

## Hallazgos y correcciones

| ID | Hallazgo del código/paquete | Riesgo | Estado / evidencia |
|---|---|---|---|
| A01 | El ZIP original incluye `storage/app/private/runia-signing.key`, clave privada real de firma, y `storage/logs/laravel.log` (~1 MB). | Crítico para la firma | Excluidos de la entrega, añadidos a `.gitignore`. Exposición anterior no se revierte al borrar el archivo. Rotar clave y actualizar confianza SDK. Los logs pueden contener datos privados; revisar antes de compartir. |
| A02 | `LeaseSigner::secret()` solo verificaba legibilidad y longitud: un archivo público o con permisos abiertos aún era aceptado por la aplicación. | Alto | Rechazo de symlink directo, ruta real bajo `public/`, permisos de grupo/otros, archivos inválidos. `RuniaKeys` impide generar dentro de `public/`. Probado de forma aislada. ACL y permisos de directorios superiores requieren revisión del host. |
| A03 | `AdminController::query()` seleccionaba `*` por defecto. Las instalaciones ya tenían selección explícita y la vista de licencias excluye hashes, por lo que no se confirma una fuga actual. Añadir futuras columnas sensibles podía exponerlas. | Medio | Listas explícitas para los 12 recursos; conservar campos de la API actual. No afecta a licenciamiento público. |
| A04 | `OwnerOnly` exigía `runia.mfa_verified` solo en producción. El login local sí pedía 2FA si estaba configurado, pero el middleware no verificaba esa marca en todas las sesiones locales. | Medio, defensa en profundidad | Exige MFA en sesiones de cualquier entorno si la cuenta está enrolada; en producción siempre. No se ha demostrado un bypass remoto. Prueba HTTP pendiente. |
| A05 | Chequeo PostgreSQL consideraba únicamente flags directos del rol actual, no membresías ni privilegios de creación. | Medio/alto | Consulta ampliada para roles elevados, roles predefinidos sensibles, CREATE de base/esquemas. Es diagnóstico, no sustituye revisión de grants, propietarios de tablas, membresías y red. Ejecutar contra PostgreSQL real. |
| A06 | ID de auditoría aceptaba cualquier cadena numérica; fuera de rango bigint podía provocar error SQL. | Bajo | Se limita al rango de bigint positivo. |
| A07 | Cache de bootstrap y logs generados dentro de distribución; ausencia de `.gitignore` y `.env.example` en raíz. | Medio | Retirados cachés y datos reales; añadidas exclusiones y plantilla sin secretos. No se elimina información de la instalación original. |
| A08 | Instalación antigua y documentación usaban puerto 8001, Angular usa 8000; instalación prevalidaba PHP 8.4.0 aunque lock de Symfony requiere 8.4.1. | Bajo, operatividad | Puerto alineado y mínimo del instalador corregido. Lock no modificado. |
| A09 | Registro de sesión depende de defaults SQL para fechas; una discrepancia temporal puede dificultar diagnóstico. | Operativo | Se escriben `created_at` y `last_seen_at` explícitamente con reloj Laravel en UTC. No confirma causa del login previo. Verificar `/login` y `/me` reales. |

## Riesgos abiertos antes de producción

- **Clave Ed25519 expuesta:** quien posea la privada puede firmar autorizaciones/manifiestos falsos que un SDK que confía en la pública antigua podría aceptar. La clave antigua no debe seguir siendo de confianza en producción. El nuevo ZIP no contiene ninguna clave de firma real.
- **Credenciales previamente compartidas:** si no se han rotado, cambiar contraseña del propietario y de PostgreSQL, recuperar MFA con secreto nuevo y rotar APP_KEY de forma controlada. No publicar códigos de recuperación ni volcar `.env`.
- **Clonación Local:** el digest de hardware lo declara el cliente; no es atestación TPM. La copia de claves de instalación, runtime y dispositivo, o la modificación de PHP, sigue siendo posible para quien controla el servidor. Las firmas y cupos reducen riesgo, no garantizan ausencia de piratería. SDK e instalador deben aplicar todas las verificaciones, incluido control de posesión de clave del dispositivo en cada operación protegida. Cloud gestionado reduce superficie.
- **Revocaciones:** no invalidan un lease ya emitido. Un programa que consulta una vez al día se entera en su siguiente consulta (un día como máximo) y, si se queda sin Internet, conserva el acceso hasta que vence su permiso (`RUNIA_OFFLINE_DAYS`, 7 días por defecto). El cupo se libera 15 minutos después del último contacto. Si se baja un plan, conserva las prestaciones hasta renovar.
- **Copias con consulta diaria:** otra máquina se rechaza siempre por el digest de hardware. Si dos servidores con la misma identidad y el mismo digest se alternan, la primera vez se avisa al propietario y la segunda se rechaza.
- **Recuperación:** activación perdida requiere revocación/transferencia y nuevas credenciales. Rotación central coordinada; no hay recuperación automática de todas las claves de instalación ni soporte TPM.
- **Distribución:** los paquetes son almacenados sin extracción en Control. El instalador debe validar manifiesto, digest y extraer ZIP de forma segura (traversal, links, tamaño, archivos especiales). El manifiesto individual puede separarse del ZIP; no es una marca forense infalible. El código de descarga se consume al comenzar, no al completar.
- **Backups:** cifrado `age` disponible, pero restauración, copias fuera del host, retención y monitoreo de espacio no validados. Un destinatario público age permite cifrar, no autentica el origen de un backup; restaurar solo archivos de procedencia verificada, en servidor aislado sin secretos ni privilegios de producción. El proceso utiliza temporales en directorio privado; interrupciones abruptas pueden dejar restos sin cifrar. Revisar y proteger el volumen.
- **PostgreSQL y despliegue:** configurar usuario app sin DDL, superusuario solo administración, red, permisos y ACL reales. El instalador requiere infraestructura previa y no ha sido probado en VPS. Rate limiting por IP/credencial y bloqueos deben medirse bajo concurrencia. No confiar en IP de proxy sin configurar correctamente proxies de confianza.
- **Dependencias:** `composer audit --locked` pendiente, incluida versión estática de Swagger. No declarar versiones seguras sin consultar avisos. Mantener `/docs` restringido; el Nginx de producción bloquea las rutas Swagger. Revisar CSP de Angular, TLS, seguridad de cookies y endpoints reales.
- **Auditoría:** el rol de ejecución no debe poder actualizar/borrar auditoría ni versiones de planes; el script de grants lo restringe, pero hay que comprobarlo. El rol de app aún tiene permisos DML sobre muchas tablas; una ejecución de código arbitrario en Laravel sigue siendo grave. Considerar roles más granulares según operación y políticas de retención.

## Rotación de la firma expuesta (antes de producción)

No regenerar automáticamente ni sustituir la clave de una instalación en uso: se rompería la confianza del SDK. Haz respaldo privado. Si aún no hay clientes reales, la rotación es más sencilla; coordina la prueba del SDK con una clave nueva y elimina la antigua de los verificadores antes de distribuir.

```bash
php artisan runia:signing-rotate stage
```

El comando imprime únicamente las públicas. Actualiza la confianza del SDK/instalador por canal confiable, prueba en desarrollo. Para el cambio controlado detén Scheduler y workers, entra en mantenimiento, ejecuta `php artisan runia:signing-rotate activate` y confirma siguiendo su prompt; reinicia procesos, comprueba `php artisan runia:keys`, pruebas SDK y `php artisan up`. Para una clave comprometida **no prolongar la confianza en la pública antigua en producción**; reemitir paquetes/manifiestos y autorizaciones que deban verificarse con la nueva clave. No confundir la rotación de APP_KEY (cifrado Laravel) con la firma Ed25519. Si no existe una clave previa en una instalación nueva, `runia:keys` genera una nueva, sin necesidad de stage.

Para APP_KEY, usar `APP_PREVIOUS_KEYS` solo durante una ventana de migración controlada, `runia:reencrypt`, revocar sesiones, retirar claves antiguas activas y conservar backups cifrados. No ejecutar `key:generate` directamente sobre una base con licencias/2FA cifrados. Revisar el procedimiento histórico de producción y ensayar restauración primero.

## Verificación

Las 47 comprobaciones criptográficas, 14 de distribución, 17 TOTP y 7 de almacenamiento seguro de claves pasan sin Laravel. No son una prueba de seguridad completa. Las pruebas HTTP/DB, concurrencia real, auditoría de dependencias y restauración siguen pendientes.
