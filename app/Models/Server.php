<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
        'ruta',
        'ruta_original',
        'nombre_original',
        'estado',
        'fecha_expiracion',
        'tamano_inicio',
        'tamano_final',
        'ip',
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
        ];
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
