# MC World Compressor — Backend

Backend de [MC World Compressor](https://github.com/MC-World-Compressor):
recibe mundos de Minecraft Java Edition comprimidos (`.zip`, `.tar` o
`.tar.gz`, hasta 4 GB, en chunks de 50 MB desde el frontend), elimina los
chunks no habitados con [Thanos](https://github.com/aternosorg/thanos) y
devuelve el mundo optimizado para descargar durante una hora.

## Stack

- PHP 8.5 (mínimo 8.4, exigido por Thanos 4) con ext-lz4 y ext-zip
- Laravel 13
- aternos/thanos 4 como librería
- SQLite (cola, caché y datos)
- Docker con procesos supervisados (web, worker y scheduler)

## API

Las rutas y respuestas son las que espera el frontend oficial:

| Método | Ruta | Descripción |
| --- | --- | --- |
| GET | `/api/test` | `{"status":"ok"}` |
| GET | `/api/cola` | Mundos pendientes + procesando |
| POST | `/api/subir` | Subida directa o por chunks (`mundo_comprimido`, `uploadId`, `fileName`, `chunkIndex`, `totalChunks`, `isLastChunk`) |
| GET | `/api/estado/{id}` | Estado, posición en cola o `download_url` |

Estados: `pendiente`, `procesando`, `listo`, `expirado` y `error_*`.

## Desarrollo local

Requisitos: PHP 8.4+ (recomendado 8.5) con ext-lz4, ext-zip, ext-intl,
ext-mbstring y pdo_sqlite; Composer 2.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan storage:link

# Terminal 1: API
php artisan serve

# Terminal 2: worker (un mundo a la vez)
php artisan queue:listen database --queue=worlds --timeout=1860

# Terminal 3: scheduler (recuperación y limpieza)
php artisan schedule:work
```

Tests:

```bash
php artisan test
./vendor/bin/pint --test
```

## Docker

```bash
docker build -t mc-world-compressor-backend .
docker run -d --name mcworldcompressor \
  -p 8000:8000 \
  -e APP_KEY=base64:... \
  -e APP_URL=https://tu-backend.example.com \
  -e DISCORD_NOTIFICACIONES_WEBHOOK=https://discord.com/api/webhooks/... \
  -v mcwc-database:/var/www/data \
  -v mcwc-storage:/var/www/storage \
  mc-world-compressor-backend
```

El contenedor migra la base de datos al arrancar. Si el volumen contiene la
SQLite de la versión anterior, la tabla `servidores` se actualiza en sitio
conservando los registros, y los mundos que quedaron atascados en
`procesando` se devuelven a la cola automáticamente.

Volúmenes importantes: `data/` (SQLite) y `storage/` (originales en
`storage/app/private`, resultados en `storage/app/public`). No montes el
volumen sobre `database/`: ocultaría las migraciones de la imagen.

## Configuración

Ver `.env.example`. Las variables propias son `DISCORD_NOTIFICACIONES_WEBHOOK`,
`CORS_ALLOWED_ORIGINS` y las `WORLD_*` (tamaño máximo, timeout de procesado
—30 minutos por intento—, intentos y workers de Thanos).

## Geolocalización

El país del cliente se resuelve con la base de datos local
[DB-IP Country Lite](https://db-ip.com/db/download/ip-to-country-lite)
(CC BY 4.0), descargada al construir la imagen Docker en `geoip/`.
Datos de geolocalización por [DB-IP.com](https://db-ip.com).

## Licencia

CC BY-NC-SA 4.0. Ver `LICENSE`.
