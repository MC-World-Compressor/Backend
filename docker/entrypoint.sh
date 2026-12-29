#!/bin/sh
# Arranque del contenedor: prepara directorios, base de datos y enlace de
# storage, y mantiene vivos web, worker y scheduler relanzando el que muera.
#
# No se usa supervisord: sus procesos hijos heredan SIGPIPE ignorado y el
# socket de Taskmaster (Thanos) se rompía, dejando el mundo en "procesando".
set -e

cd /var/www

mkdir -p \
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
    bootstrap/cache

# La SQLite vive en /var/www/data, fuera de database/: si el volumen se
# monta sobre database/ oculta las migraciones de la imagen y Laravel cree
# que no hay nada que migrar. La migración actualiza la tabla en sitio
# conservando los registros de la versión anterior.
DB_FILE="${DB_DATABASE:-/var/www/data/database.sqlite}"
mkdir -p "$(dirname "$DB_FILE")"
if [ ! -f "$DB_FILE" ]; then
    touch "$DB_FILE"
fi

if [ -z "$APP_KEY" ] && [ ! -f .env ]; then
    echo "AVISO: no hay APP_KEY ni .env; genera una clave y pásala por entorno." >&2
fi

php artisan migrate --force
php artisan storage:link || true
php artisan config:clear
php artisan route:clear
php artisan view:clear

chown -R www-data:www-data database data storage bootstrap/cache

# Comando manual (p. ej. `docker run imagen php artisan tinker`).
if [ "$#" -gt 0 ]; then
    exec "$@"
fi

export HOME=/var/www
export TMPDIR=/tmp

start_web() {
    runuser -u www-data -- php artisan serve --host=0.0.0.0 --port=8000 &
    WEB_PID=$!
}

start_queue() {
    runuser -u www-data -- php artisan queue:listen database --queue=worlds --sleep=3 --tries=3 --timeout=1860 &
    QUEUE_PID=$!
}

start_schedule() {
    runuser -u www-data -- php artisan schedule:work &
    SCHEDULE_PID=$!
}

stop_all() {
    trap - TERM INT
    kill -TERM "$WEB_PID" "$QUEUE_PID" "$SCHEDULE_PID" 2>/dev/null || true
    wait "$WEB_PID" "$QUEUE_PID" "$SCHEDULE_PID" 2>/dev/null || true
    exit 0
}

trap stop_all TERM INT

start_web
start_queue
start_schedule

while true; do
    sleep 2

    if ! kill -0 "$WEB_PID" 2>/dev/null; then
        echo "El servidor web murió; relanzando." >&2
        start_web
    fi

    if ! kill -0 "$QUEUE_PID" 2>/dev/null; then
        echo "El worker de mundos murió; relanzando." >&2
        start_queue
    fi

    if ! kill -0 "$SCHEDULE_PID" 2>/dev/null; then
        echo "El scheduler murió; relanzando." >&2
        start_schedule
    fi
done
