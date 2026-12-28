# Parche de listados Runia Control API v1.4

Base: Runia Control API v1.3 comercial. Extraer el contenido de este ZIP directamente en la raíz del backend existente (`runia-api`, donde está `artisan`). Reemplaza únicamente los controladores AdminController y SalesController, agrega ListQuery, actualiza OpenAPI y agrega una prueba. Si has modificado estos controladores, compara los cambios antes de sobrescribir. No se reemplazan .env, vendor, seeders, rutas, migraciones ni claves.

```bash
php artisan optimize:clear
php artisan route:list --path=api
php artisan serve --host=127.0.0.1 --port=8000
```

No requiere Composer install, migraciones ni reinicializar PostgreSQL si ya funciona la API comercial. Los parámetros de consulta son aditivos. La autenticación de propietario y el protocolo de licenciamiento siguen iguales.

## Verificación

Pruebas de integración opcionales en una base de datos separada `runia_control_test` (no la base principal): `php artisan test --filter=ListQueryTest`. No se ejecutaron aquí por falta de Composer y PostgreSQL. La prueba protege el nombre de la BD antes de reinicializar esquemas.

El filtro por fechas usa inicio inclusivo y fin exclusivo; Angular transforma las fechas de su zona horaria. Las vigencias de licencias filtran registros con estado activo; la disponibilidad del producto y cliente sigue siendo verificada por el motor de licenciamiento. Búsqueda literal ILIKE parametrizada, columnas de orden limitadas a una lista permitida. Los montos se ordenan en moneda original, sin conversión.
