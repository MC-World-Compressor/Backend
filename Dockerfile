# MC World Compressor — Backend (Laravel 13 + PHP 8.5 + Thanos 4)
#
# Un solo contenedor, como hasta ahora, pero con los procesos vigilados por
# el entrypoint: servidor web, worker de la cola (un mundo a la vez) y
# scheduler, relanzando el que muera. Antes se lanzaban con
# `npm start & php-fpm` sin supervisión: si el worker moría, nadie lo
# relanzaba y los mundos se quedaban sin procesar en silencio.
FROM php:8.5-cli

# Dependencias del sistema y extensiones PHP.
# ext-lz4 es necesaria para chunks LZ4 (Minecraft 1.20.5+); antes solo se
# instalaba la librería del sistema, no la extensión de PHP.
RUN apt-get update && apt-get install -y --no-install-recommends \
        curl \
        ca-certificates \
        unzip \
        sqlite3 \
        libzip-dev \
        libicu-dev \
        libsqlite3-dev \
        liblz4-dev \
        libonig-dev \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        mbstring \
        zip \
        pdo_sqlite \
        pcntl \
        sockets \
        bcmath \
    && curl -fsSL https://github.com/kjdev/php-ext-lz4/archive/refs/tags/0.8.2.tar.gz -o /tmp/php-ext-lz4.tar.gz \
    && mkdir -p /tmp/php-ext-lz4 \
    && tar -xzf /tmp/php-ext-lz4.tar.gz -C /tmp/php-ext-lz4 --strip-components=1 \
    && cd /tmp/php-ext-lz4 \
    && phpize \
    && ./configure --with-lz4-includedir=/usr \
    && make -j"$(nproc)" \
    && make install \
    && docker-php-ext-enable lz4 \
    && cd / \
    && rm -rf /tmp/php-ext-lz4 /tmp/php-ext-lz4.tar.gz \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Composer
COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www

# Dependencias PHP primero, para aprovechar la caché de capas.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# Código de la aplicación.
COPY . .

# País por IP con base de datos local DB-IP Country Lite (gratuita,
# CC BY 4.0, ~8 MB; datos de DB-IP.com). Se descarga la del mes en curso
# o, si aún no está, la del mes anterior. Si la descarga falla, la imagen
# se construye igual y el país queda vacío.
RUN mkdir -p geoip \
    && (curl -fsSL "https://download.db-ip.com/free/dbip-country-lite-$(date -u +%Y-%m).mmdb.gz" \
        || curl -fsSL "https://download.db-ip.com/free/dbip-country-lite-$(date -u -d 'last month' +%Y-%m).mmdb.gz") \
        | gzip -dc > geoip/dbip-country-lite.mmdb \
    || echo "Aviso: no se pudo descargar la base de datos de países"

RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p \
        database \
        data \
        storage/app/private/chunks \
        storage/app/private/mundos_pendientes \
        storage/app/private/temp \
        storage/app/public/mundos_procesados \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && rm -rf public/storage \
    && php artisan storage:link \
    && chown -R www-data:www-data /var/www \
    && chmod +x docker/entrypoint.sh

# Límites de subida: el frontend sube en chunks de 50 MB.
RUN { \
        echo "upload_max_filesize = 64M"; \
        echo "post_max_size = 64M"; \
        echo "max_input_time = 300"; \
        echo "max_execution_time = 300"; \
        echo "memory_limit = 1024M"; \
    } > /usr/local/etc/php/conf.d/uploads.ini

ENV APP_ENV=production \
    APP_DEBUG=false \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/var/www/data/database.sqlite \
    QUEUE_CONNECTION=database \
    SESSION_DRIVER=file \
    PHP_CLI_SERVER_WORKERS=4

EXPOSE 8000

HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/up || exit 1

ENTRYPOINT ["docker/entrypoint.sh"]
