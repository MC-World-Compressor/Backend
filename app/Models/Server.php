<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Un mundo subido para comprimir.
 *
 * Se mantiene la tabla y las columnas históricas (`servidores`, `estado`,
 * `ruta`, ...) para que la SQLite de producción se pueda migrar en sitio y
 * para que la API siga respondiendo igual. El código nuevo va en inglés, con
 * comentarios en español.
 */
class Server extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pendiente';

    public const STATUS_PROCESSING = 'procesando';

    public const STATUS_READY = 'listo';

    public const STATUS_EXPIRED = 'expirado';

    public const STATUS_ERROR = 'error_procesamiento';

    public const STATUS_ERROR_NOT_FOUND = 'error_procesamiento_no_encontrado';

    public const STATUS_ERROR_TIMEOUT = 'error_job_timeout_or_failed';

    protected $table = 'servidores';

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = 'fecha_actualizacion';

    protected $fillable = [
        'uuid',
        'legacy_id_access',
        'ruta',
        'ruta_original',
        'nombre_original',
        'estado',
        'fecha_expiracion',
        'tamano_inicio',
        'tamano_final',
        'ip',
        'user_agent',
        'device_type',
        'os',
        'browser',
        'browser_version',
        'country_code',
        'country_name',
        'accept_language',
        'upload_id',
        'intentos',
        'started_at',
        'heartbeat_at',
        'finished_at',
        'processing_token',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'fecha_creacion' => 'datetime',
            'fecha_actualizacion' => 'datetime',
            'fecha_expiracion' => 'datetime',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'finished_at' => 'datetime',
            'tamano_inicio' => 'float',
            'tamano_final' => 'float',
            'intentos' => 'integer',
            'legacy_id_access' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Server $server): void {
            $server->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * Identificador público: el UUID. El id numérico queda como número
     * interno de mundo y solo sigue valiendo en la API para los mundos
     * anteriores al cambio (enlaces antiguos).
     */
    public function publicId(): string
    {
        return $this->uuid ?: (string) $this->id;
    }

    public static function findByPublicId(int|string $id): ?Server
    {
        if (Str::isUuid((string) $id)) {
            return static::query()->where('uuid', (string) $id)->first();
        }

        if (is_numeric($id)) {
            return static::query()
                ->where('id', (int) $id)
                ->where('legacy_id_access', true)
                ->first();
        }

        return null;
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('estado', self::STATUS_PENDING);
    }

    public function scopeQueued(Builder $query): Builder
    {
        return $query->whereIn('estado', [self::STATUS_PENDING, self::STATUS_PROCESSING]);
    }

    public function isError(): bool
    {
        return str_starts_with((string) $this->estado, 'error');
    }
}
