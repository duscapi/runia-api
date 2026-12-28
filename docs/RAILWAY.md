# Runia en Railway

En Railway queda la API que usan las apps. El panel lo sigues abriendo en tu PC, conectado a la base de Railway: las rutas de administración responden 403 desde Internet.

Se usan tus mismas claves (`APP_KEY` y la de firma), así las apps ya compiladas siguen reconociendo a Runia.

## Primera vez

1. En railway.com crea un proyecto con **PostgreSQL** (deja el nombre `Postgres`) y agrega un **Empty Service** llamado `runia-api`.
2. En `Postgres` > Variables copia `DATABASE_PUBLIC_URL`. En tu carpeta de runia-api:
   ```bash
   bash deploy/railway/preparar.sh copiar 'postgresql://…'
   bash deploy/railway/preparar.sh variables
   ```
   Si tu `APP_KEY` se compartió alguna vez, antes de ambos: `bash deploy/railway/preparar.sh clave`.
   Lo primero lleva tu base local a Railway (solo si allá está vacía). Lo segundo crea `railway-variables.txt`.
3. En `runia-api` > Settings > Networking pulsa **Generate Domain**.
4. En `runia-api` > Variables > **Raw Editor** pega el contenido de `railway-variables.txt`. Después borra el archivo.
5. Sube el código:
   ```bash
   npm i -g @railway/cli
   railway login
   railway link
   railway up
   ```
6. Abre `https://TU-DOMINIO/api/v1/health`: debe decir `ok`.

## Panel con los datos de Railway

```bash
bash deploy/railway/preparar.sh panel 'postgresql://…'
php artisan serve --env=nube --port=8000
```

Crea `.env.nube`; tu `.env` no cambia. `.env.nube` tiene la contraseña de la base: no lo subas a Git.

## Actualizar

`railway up`. Las migraciones corren solas al arrancar.

## Copias

```bash
pg_dump 'postgresql://…' -Fc -f runia-$(date +%F).dump
```

Hazla cada semana y guárdala fuera de tu PC, junto con `APP_KEY` y `runia-signing.key`. Sin la clave de firma habría que recompilar todas las apps.

## Consumo

Railway cobra el tiempo que un servicio está encendido, aunque nadie lo use. Activa **Settings > Deploy > Serverless** en `runia-api` y en `runia-panel`, y vuelve a desplegar: se duermen a los 5 o 10 minutos sin uso y despiertan con la primera visita, que tarda unos segundos más. `Postgres` se queda encendida.

Para que puedan dormir, Runia no usa tareas de cada minuto (`RUNIA_ON_DEMAND=true`, por defecto en Railway): avisos y limpieza se hacen al usarla. La copia diaria programada necesita `RUNIA_ON_DEMAND=false`, que la deja siempre encendida.

El servidor usa de 3 a 6 hilos de PHP para no ocupar memoria de más. Si algún día se queda corto, súbelo con `RUNIA_THREADS` y `RUNIA_MAX_THREADS`.

## Límites conocidos

- La API usa el usuario administrador de la base que da Railway; `runia:security-check` lo señala. Para separarlo está `deploy/grants.sql`.
- Los archivos subidos a distribución privada se pierden en cada despliegue si no agregas un volumen en `/app/storage/app/runia-artifacts`.
