# Runia Control en Railway: API pública para las apps. El panel se usa desde tu
# PC (docs/RAILWAY.md); aquí las rutas de administración quedan cerradas.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM dunglas/frankenphp:1-php8.4
RUN install-php-extensions pdo_pgsql zip opcache
WORKDIR /app
COPY --from=vendor /app /app
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/private bootstrap/cache \
 && chmod 700 storage/app/private
CMD ["bash", "deploy/railway/start.sh"]
