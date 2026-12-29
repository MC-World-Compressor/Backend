<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Límites de subida y procesado de mundos
    |--------------------------------------------------------------------------
    |
    | El frontend oficial sube en chunks de 50 MB y anuncia un máximo de
    | 4 GB. Se mantiene ese máximo; el chunk admitido es algo mayor para no
    | romper clientes que redondeen el tamaño de otra forma.
    |
    */

    'max_upload_bytes' => (int) env('WORLD_MAX_UPLOAD_BYTES', 4 * 1024 * 1024 * 1024),
    'max_chunk_bytes' => (int) env('WORLD_MAX_CHUNK_BYTES', 64 * 1024 * 1024),
    'max_chunks' => (int) env('WORLD_MAX_CHUNKS', 10000),
    'chunk_ttl_hours' => (int) env('WORLD_CHUNK_TTL_HOURS', 24),

    // Un solo mundo a la vez: la VM de producción no es muy potente.
    'processing_timeout' => (int) env('WORLD_PROCESSING_TIMEOUT', 1800),
    'max_attempts' => (int) env('WORLD_MAX_ATTEMPTS', 3),
    'heartbeat_enabled' => (bool) env('WORLD_HEARTBEAT_ENABLED', true),
    'heartbeat_interval' => (int) env('WORLD_HEARTBEAT_INTERVAL', 30),
    'heartbeat_stale_after' => (int) env('WORLD_HEARTBEAT_STALE_AFTER', 180),
    'thanos_workers' => (int) env('WORLD_THANOS_WORKERS', 2),

    // Protección frente a archivos descomprimidos desproporcionados.
    'max_extracted_bytes' => (int) env('WORLD_MAX_EXTRACTED_BYTES', 16 * 1024 * 1024 * 1024),
    'max_extracted_files' => (int) env('WORLD_MAX_EXTRACTED_FILES', 500000),

    // URL pública del frontend, para el enlace de estado del webhook.
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'https://mcworldcompressor.vercel.app'), '/'),

    // Base de datos local de país por IP (DB-IP Country Lite, MMDB).
    // La descarga el Dockerfile al construir la imagen; si falta, el país
    // simplemente queda vacío.
    'geoip_database_path' => env('GEOIP_DATABASE_PATH', base_path('geoip/dbip-country-lite.mmdb')),

    // El resultado se conserva una hora, como hasta ahora.
    'ready_retention_hours' => (int) env('WORLD_READY_RETENTION_HOURS', 1),
];
