# Reescritura a Laravel 13 — plan por fases

Estado: fases 1–6 hechas en local en la rama `rewrite/laravel-13`, creada
desde el contenido de `stable` (`c762315`). La reescritura sigue sin subir;
el contenido de `stable` ya se restauró en la `main` de GitHub el
2026-12-26 (ver Decisiones).

## Versiones elegidas

- Laravel 13.49.0 (13.x requiere PHP 8.3–8.5/8.6 según la tabla de soporte;
  seguridad hasta el 17-03-2028).
- PHP 8.5.14 en local y como objetivo de producción. `composer.json` exige
  `^8.4` porque Thanos 4 lo exige; Laravel 13 por sí solo pediría 8.3.
- aternos/thanos v4.0.0 (última estable, 2026-12-08; requiere PHP >= 8.4,
  sugiere ext-lz4 para chunks LZ4 de Minecraft 1.20.5+). Su API ya no es
  `setMinInhabitedTime()` + `AnvilWorld`: ahora son patrones
  (`InhabitedTimePattern`, `ForceLoadedChunkPatternFactory`) y
  `World::open()` + `snap($world, $destination)`.
- ext-lz4 y ext-zip declaradas como requisitos en Composer para fallar pronto
  si faltan, en vez de fallar procesando un mundo.

## Contrato API actual que hay que mantener

Rutas (hoy en `routes/web.php` con middleware `api`; en la reescritura irán a
`routes/api.php` manteniendo las mismas URL):

- `GET /` y `GET /subidas`, `GET /uploads`: vistas.
- `GET /api/test` → `{"status":"ok"}`.
- `GET /api/cola` → `{"cola": N}` contando `pendiente` + `procesando`.
- `POST /api/subir` (campo `mundo_comprimido`, opcionalmente por chunks con
  `uploadId`, `fileName`, `chunkIndex`, `totalChunks`, `isLastChunk`):
  - chunk intermedio → `200 {"status":"ok","message":"Chunk X recibido"}`;
  - chunk que falta al ensamblar → `400 {"error":"Falta el chunk X"}`;
  - sin archivo → `400 {"error":"No se ha subido ningún archivo ..."}`;
  - éxito → `201 {"message":"Archivo subido y procesado.","servidor_id":ID,"estado":"pendiente"}`;
  - error → `500 {"error":"Error en el procesamiento del archivo: ..."}`.
- `GET /api/estado/{id}`:
  - no existe → `404 {"error":"Servidor no encontrado"}`;
  - `listo` → `estado`, `download_url`, `fecha_expiracion`, `fecha_creacion`,
    `tamano_inicio`, `tamano_final`;
  - `pendiente` → `estado`, `cola` como `"posicion/total"` (solo pendientes);
  - `procesando`/`expirado` → `estado`, fechas y tamaños;
  - resto de estados → `200 {"estado":..., "error":"El servidor no ha podido procesarse..."}`.
- `POST /api/comprimir`: síncrono, solo ZIP, devuelve `{"download_url":...}`
  o `500 {"error":...}`. Dudoso si el frontend lo usa todavía.

Estados actuales: `pendiente`, `procesando`, `listo`, `expirado` y errores
`error_procesamiento`, `error_procesamiento_no_encontrado`,
`error_job_timeout_or_failed`. Expiración: subida +1 día; al terminar, +1 hora.
Salida: ZIP con carpeta raíz del mundo dentro, nombre
`<nombre>_compressed.zip` en `mundos_procesados/`. Notificaciones Discord en
subido/procesando/listo/error/expirado.

## Por qué hoy se quedan mundos colgados (diagnóstico)

1. El job se despacha sin ID de servidor y coge el `pendiente` más antiguo.
   Si existe cualquier servidor en `procesando`, el job se libera 60 s
   (`release(60)`) sin tocar ese servidor.
2. Si la máquina/contenedor muere procesando, el servidor queda en
   `procesando` para siempre: no hay `started_at`, heartbeat, intentos ni
   ningún proceso que lo recupere. Al reiniciar, el job de la cola vuelve a
   estar disponible (driver database, `retry_after` 90 s), pero al ejecutarse
   ve un servidor en `procesando` —el suyo— y se libera una y otra vez.
   Cuando agota intentos, `failed()` no puede arreglarlo porque ese job nunca
   llegó a reclamar el servidor (`$this->servidor` es null).
3. `timeout` del job = 300 s pero `retry_after` = 90 s: la cola puede entregar
   el mismo job a otro worker mientras aún se está procesando. El proceso de
   Thanos además va sin timeout propio.
4. Ante cualquier excepción se marca error y se borra el ZIP original, sin
   reintentos útiles: un fallo transitorio pierde el mundo.
5. La limpieza horaria expira también `pendiente`/`procesando` si pasó su
   `fecha_expiracion` (subida +1 día), borrando el archivo aunque esté en cola
   o procesándose.
6. Subida por chunks sin validar: `uploadId`/`fileName` se usan tal cual en
   rutas (path traversal), el ensamblado abre en modo append (reintentar el
   último chunk duplica contenido), lee chunks enteros en memoria, no hay
   limpieza de chunks abandonados ni límite de tamaño total.
7. Extracción ZIP/TAR sin protección zip-slip ni límites (zip bombs), y el
   original se guarda en el disco público (descargable si se conoce la ruta).

## Diseño propuesto para la reescritura

- Un job por servidor, con su ID: `ProcessWorldJob(servidorId)`, único por
  servidor (`ShouldBeUnique`), con `tries`, `backoff` y `timeout` coherentes
  y `retry_after` mayor que el timeout.
- Reclamo atómico del servidor (`pendiente -> procesando` con
  `lockForUpdate`/update condicional) y columnas `intentos`, `started_at`,
  `heartbeat_at`, `finished_at`, `error` (mensaje interno, no expuesto tal
  cual si no se quiere).
- Recuperación: comando programado cada minuto que detecta `procesando` sin
  heartbeat reciente y lo devuelve a `pendiente` (o a error si agotó
  intentos) y redespacha su job. Así, si la máquina muere, al volver se
  recupera solo. El worker además debe correr supervisado (en Docker, un
  proceso por contenedor o supervisor; hoy `npm start` lanza serve +
  schedule + queue + php-fpm en el mismo contenedor sin supervisión: si el
  worker muere, nadie lo relanza y la cola se para en silencio).
- Concurrencia configurable (hoy 1 a la vez por el chequeo de `procesando`;
  mantener 1 por defecto con semáforo/lock, no con estado en BD).
- Thanos como librería (issue #2), sin carpeta `thanos/` en la raíz ni proceso
  externo; patrones equivalentes al CLI: force-loaded + inhabited > 0.
  Ojo: `/api/comprimir` usaba umbral 1 (borra también inhabited = 1) y el job
  umbral 0; unificar a 0 salvo que se decida otra cosa.
- Originales en disco privado; solo el resultado en público (o descarga por
  ruta firmada manteniendo `download_url`).
- Chunks: validar IDs (UUID/alfanumérico), tamaños e índices; ensamblado en
  streaming a fichero temporal nuevo (nunca append), verificación de tamaño
  total, limpieza de subidas abandonadas.
- Extracción segura: validar entradas del ZIP/TAR (sin rutas absolutas ni
  `..`), límites de ficheros/tamaño descomprimido, buscar `level.dat`.
- Limpieza: expirar solo `listo` (y errores viejos), nunca `pendiente` o
  `procesando` recientes; los atascados los trata la recuperación.
- Tests de contrato API + tests del ciclo de vida con un mundo fixture
  pequeño, incluido el caso "worker muere a mitad y se recupera".

## Fases

1. **Base** (hecha): Laravel 13 desde cero, PHP 8.5, Thanos 4, tests y Pint
   en verde, `composer audit` limpio.
2. **Contrato y datos**: rutas API idénticas, modelo/migración de servidores
   con columnas de recuperación, respuestas calcadas, tests de contrato.
3. **Subida**: directa y por chunks segura, disco privado, validación.
4. **Procesado**: job por servidor, Thanos 4 como librería, extracción y
   reempaquetado seguros, notificaciones Discord.
5. **Recuperación y limpieza**: heartbeat, comando de rescate, expiración
   correcta, limpieza de temporales/chunks.
6. **Despliegue**: Dockerfile PHP 8.5 con ext-lz4, worker supervisado,
   scheduler, healthcheck, README y `.env.example` al día.
7. **Cierre**: comparar comportamiento con `stable`, decidir qué hacer con la
   `main` remota divergente y con las PR de Dependabot #11/#12, y subir.

## Decisiones tomadas (2026-12-26)

- Frontend oficial y fork de Papela revisados: usan `/api/subir` por chunks
  de 50 MB (máx. 4 GB, zip/tar/tar.gz), `/api/cola` y `/api/estado/{id}`.
  No usan `/api/comprimir` ni las vistas del backend, así que no se han
  recreado. El fork solo añade Monetag sobre el oficial.
- SQLite en producción. La migración actualiza la tabla `servidores` en
  sitio conservando datos. Contrastada el 2026-12-26 con una copia de la BD
  real (4.816 servidores, sin ninguno pendiente/procesando/listo en ese
  momento): integridad correcta, datos y estados intactos tras migrar, y la
  API responde sobre la copia migrada. No se necesita su `.env` para seguir;
  solo `APP_KEY` y el webhook de Discord al desplegar.
- La BD real también mostró 955 jobs fallidos históricos: la causa mayor
  era no encontrar `level.dat` (629), seguida de intentos agotados, ZIP
  ilegibles, Thanos externo y disco lleno. Por eso un archivo inválido ya
  no se reintenta, `/api/estado` devuelve el motivo seguro, las sesiones
  salen de SQLite (`SESSION_DRIVER=file`) y el original de un error
  definitivo se borra al instante, como hacía el código anterior (pesan
  ~0,7 GB de media).
- Un mundo a la vez (VM poco potente). Antes el timeout del job era de
  5 minutos (300 s), no 15; ahora 30 minutos por intento, 3 intentos con
  backoff, heartbeat cada 30 s y rescate si no hay heartbeat en 3 minutos.
- Descarga: resultado en disco público con nombre no adivinable y misma
  `download_url` (el frontend parsea el nombre desde la URL); el original
  pasa a disco privado.
- Notificaciones Discord igual que antes, más aviso de mundo recuperado.
- Código en inglés con comentarios en español; tabla/columnas/API en español
  como hasta ahora.
- Docker actualizado: PHP 8.5, ext-lz4 compilada desde kjdev/php-ext-lz4
  0.8.2 (PECL no publica release para PHP 8.5), entrypoint que vigila web +
  worker + scheduler, healthcheck y migración al arrancar. El worker usa
  `queue:listen` (proceso nuevo por job): con `queue:work` de larga duración
  el snap() de Thanos/Taskmaster se colgaba en el stream_select().

- El contenido de `stable` ya está en `main` en GitHub (2026-12-26, a
  petición de Markos): dos commits restauran el árbol de `stable`
  (`c762315`) sobre la antigua `main`, sin force-push; árboles idénticos
  verificados. La reescritura sigue sin subir, pendiente de confirmación.

## Dudas abiertas

- ¿Commits en español y trabajo con PR, o directo a la rama?
- Las PR de Dependabot #11/#12 al subir esta rama.
