# Reconstrucción

La carpeta recibida tenía copiado encima el proyecto TAVO. Se habían perdido los archivos de Runia con el mismo nombre y `composer install` producía un proyecto que no arrancaba.

**Sin cambios:** controladores, servicios, comandos `runia:*`, middleware, modelos, migraciones `0001_*`, `2026_12_08_*` y `2026_12_09_*`, rutas `routes/api/*`, scripts de `deploy/` y `tools/`, documentación y OpenAPI.

**Reescrito** según esos archivos, la documentación y las pruebas: `bootstrap/app.php`, `app/Providers/AppServiceProvider.php` (límites de peticiones), `routes/api.php`, `routes/console.php`, `app/Http/Controllers/HealthController.php`, `config/*` (salvo `sanctum.php`, donde solo se agregó el puerto 4200), `composer.json`, `composer.lock`, `phpunit.xml`, `.env.example`, `.gitignore`, `README.md` y `AGENTS.md`.

**Quitado:** módulos, migraciones, SQL, rutas, pruebas, documentación y despliegue de TAVO.

**Prueba corregida:** `RuniaControlTest` emitía una licencia mensual sin vencimiento, algo que la propia API rechaza.

Si conservas una copia de los archivos originales, compárala con los reescritos: puede haber ajustes tuyos que no se podían deducir. Los límites sin valor documentado son una elección: login 20/min por IP y 5/min por cuenta, panel 300/min, activación y descarga 10/min por IP.

## Si llegaste a ejecutar `migrate` en la carpeta mezclada

Esa carpeta contenía las migraciones de TAVO. Si se ejecutó contra la base de Runia, pueden existir tablas de TAVO dentro de ella. No borres nada a mano: haz un respaldo y revisa `select migration from migrations order by id`.
