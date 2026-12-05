# Imagen para Vercel (Container Runtime): Laravel + FrankenPHP sirviendo la API y el frontend
# compilado desde el mismo dominio. Basada en la guía de Vercel "Laravel PHP with Docker".
# Las variables de entorno (.env) las inyecta Vercel al iniciar el contenedor: la imagen no las lleva.

# 1. Frontend: Vite compila en ../backend/public/spa
FROM node:22-bookworm-slim AS frontend
WORKDIR /src/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

# 2. PHP 8.4 con las extensiones que usa la aplicación
FROM dunglas/frankenphp:1-php8.4-bookworm AS base
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && install-php-extensions pdo_mysql intl zip opcache \
    && printf '%s\n' \
        'expose_php=Off' \
        'upload_max_filesize=4M' \
        'post_max_size=5M' \
        'opcache.validate_timestamps=0' \
        > "$PHP_INI_DIR/conf.d/zz-libreria.ini"
WORKDIR /app

# 3. Dependencias de Composer y código del backend
FROM base AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --optimize-autoloader --prefer-dist
COPY backend/ ./
COPY --from=frontend /src/backend/public/spa ./public/spa
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && composer dump-autoload --no-dev --classmap-authoritative \
    # Vistas, eventos y rutas se pueden cachear al compilar; la configuración no, porque
    # depende de las variables que Vercel inyecta al arrancar.
    && php artisan view:cache \
    && php artisan event:cache \
    && php artisan route:cache

# 4. Imagen final
FROM base AS runtime
COPY --from=dependencies --chown=www-data:www-data /app /app
COPY Caddyfile /etc/frankenphp/Caddyfile
RUN setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R www-data:www-data /config/caddy /data/caddy
ENV PORT=80 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr
USER www-data
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
