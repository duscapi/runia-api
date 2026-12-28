# Despliegue y operaciones

El script `deploy/install.sh` crea una **instalación nueva** sobre Ubuntu/Debian con PostgreSQL, Nginx, PHP-FPM y una SPA Angular ya compilada. Requiere dependencias instaladas y TLS válido previamente obtenido. No ejecutar sobre una instalación existente; para actualizaciones seguir `deploy/migrate.sh` y respaldos verificados. Documentación histórica detallada: `historial/INSTALACION-PRODUCCION-V2.2.md` (consultar junto con la auditoría actual).

Antes de instalar: rotar credenciales expuestas, generar claves de producción nuevas, definir DNS/TLS, red privada administrativa, PostgreSQL y destinatario público age. El destinatario es público; guardar la identidad privada de restauración fuera del VPS. `deploy/grants.sql` concede permisos al rol de ejecución y revoca DDL por diseño; el chequeo de seguridad también comprueba membresías y privilegios de creación. Las migraciones se ejecutan con el propietario de estructuras.

```bash
sudo bash deploy/install.sh /ruta/api /ruta/angular/dist/runia-control-web/browser
```

La ruta Angular debe contener `index.html`. El instalador no crea certificados, DNS ni infraestructura de VPN; exige que estén disponibles. Probar en VPS de staging antes de producción.

Verificar `runia:security-check`, login 2FA, `/api/v1/health`, Scheduler, backup y restauración, Nginx/HTTPS, acceso administrativo desde IP autorizada y rechazo desde fuera. Auditar Composer y Angular. Revisar disponibilidad y alertas externas. Configurar retención y copias externas; no se implementó eliminación automática de backups para evitar pérdida accidental.

No usar `php artisan serve` en producción. No ejecutar Composer con la identidad del servicio de producción ni publicar `.env`, `storage`, `vendor` o la raíz del proyecto. Mantener `public/` como única entrada Laravel y la SPA estática en su propio directorio.
