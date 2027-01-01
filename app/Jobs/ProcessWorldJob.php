<?php

namespace App\Jobs;

use App\Models\Server;
use App\Notifications\WorldStatusNotification;
use App\Services\WorldProcessor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Procesa un mundo concreto.
 *
 * Frente a la versión anterior: el job lleva el ID del servidor (antes
 * cogía el pendiente más antiguo y, si había algo en "procesando", se
 * liberaba sin tocarlo, dejando mundos colgados para siempre si la máquina
 * moría). Aquí el reclamo es atómico, hay heartbeat mientras se procesa y
 * los reintentos conservan el archivo original.
 *
 * Se asume un único worker de la cola "worlds" (un mundo a la vez, como se
 * quiere para la VM de producción); el reclamo atómico y el job único
 * protegen frente a duplicados aunque se arranque otro worker.
 */
class ProcessWorldJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $tries;

    /**
     * @var array<int, int>
     */
    public array $backoff = [60, 300, 900];

    protected ?string $processingToken = null;

    /** @var resource|null */
    protected $heartbeatProcess = null;

    public function __construct(
        public int $serverId,
    ) {
        $this->timeout = max(60, (int) config('worlds.processing_timeout'));
        $this->tries = max(1, (int) config('worlds.max_attempts'));
        $this->onQueue('worlds');
    }

    public function uniqueId(): string
    {
        return 'world-'.$this->serverId;
    }

    public function uniqueFor(): int
    {
        // Corto a propósito: si el worker muere, el lock único no debe
        // bloquear el redespacho de la recuperación durante horas. Los
        // duplicados que puedan aparecer los frena el reclamo atómico.
        return max(240, (int) config('worlds.heartbeat_stale_after') + 60);
    }

    public function handle(WorldProcessor $processor): void
    {
        $server = $this->claim();

        if ($server === null) {
            return;
        }

        Notification::send(
            new AnonymousNotifiable,
            new WorldStatusNotification($server, 'procesando', "El mundo '{$server->id}' está siendo procesado."),
        );

        $this->startHeartbeat($server);

        try {
            $result = $processor->process($server, fn () => $this->touchHeartbeat($server));
        } catch (Throwable $e) {
            $this->stopHeartbeat();

            // Un archivo corrupto, sin level.dat o fuera de límites no va a
            // arreglarse reintentando: en producción era la mayoría de los
            // errores y solo servía para tardar más en avisar al usuario.
            if ($this->isInvalidArchive($e)) {
                $this->markFinalFailure($server, $e);

                return;
            }

            $this->handleFailure($server, $e);
            throw $e;
        }

        $this->stopHeartbeat();

        $updated = Server::query()
            ->whereKey($server->id)
            ->where('processing_token', $this->processingToken)
            ->update([
                'ruta' => $result['path'],
                'estado' => Server::STATUS_READY,
                'fecha_expiracion' => now()->addHours((int) config('worlds.ready_retention_hours')),
                'tamano_final' => $result['size_mb'],
                'heartbeat_at' => null,
                'finished_at' => now(),
                'processing_token' => null,
                'error' => null,
            ]);

        if ($updated === 0) {
            // Otro intento se hizo cargo mientras tanto; no pisar su estado.
            Log::warning('El procesado terminó pero el servidor ya no estaba reclamado por este job.', [
                'server_id' => $server->id,
            ]);

            return;
        }

        $processor->deleteOriginal([$server->ruta_original, $server->ruta]);

        Log::info('Mundo procesado.', [
            'server_id' => $server->id,
            'removed_chunks' => $result['removed_chunks'],
            'size_mb' => $result['size_mb'],
        ]);

        Notification::send(
            new AnonymousNotifiable,
            new WorldStatusNotification($server, 'listo', "El mundo '{$server->id}' ha sido procesado."),
        );
    }

    public function failed(Throwable $exception): void
    {
        $server = Server::query()->find($this->serverId);

        if ($server === null || $server->estado === Server::STATUS_READY || $server->estado === Server::STATUS_EXPIRED) {
            return;
        }

        // Solo se marca error definitivo si ya se agotaron los intentos; si
        // no, la recuperación lo devolverá a la cola.
        if ($server->intentos >= $this->tries) {
            $originalPaths = [$server->ruta_original, $server->ruta];
            $server->forceFill([
                'ruta' => null,
                'ruta_original' => null,
                'estado' => Server::STATUS_ERROR,
                'heartbeat_at' => null,
                'finished_at' => now(),
                'processing_token' => null,
                'error' => $exception->getMessage(),
            ])->save();
            $this->deleteOriginal($originalPaths);

            Notification::send(
                new AnonymousNotifiable,
                new WorldStatusNotification(
                    $server,
                    'error',
                    "El mundo '{$server->id}' ha tenido un error.",
                    $exception->getMessage(),
                ),
            );
        }
    }

    /**
     * Reclama el servidor de forma atómica. Devuelve null si no hay nada que
     * hacer (ya listo/expirado o sin intentos restantes).
     */
    private function claim(): ?Server
    {
        $server = Server::query()->find($this->serverId);

        if ($server === null || in_array($server->estado, [Server::STATUS_READY, Server::STATUS_EXPIRED], true)) {
            return null;
        }

        if ($server->intentos >= $this->tries) {
            $this->markExhausted($server);

            return null;
        }

        $this->processingToken = (string) Str::uuid();

        // Se puede reclamar si está pendiente o si quedó en "procesando"
        // sin heartbeat reciente (intento anterior muerto). Si hay otro
        // intento vivo con heartbeat fresco, este job no hace nada.
        $staleThreshold = now()->subSeconds(max(30, (int) config('worlds.heartbeat_stale_after')));

        $claimed = Server::query()
            ->whereKey($server->id)
            ->where(function ($query) use ($staleThreshold): void {
                $query->where('estado', Server::STATUS_PENDING)
                    ->orWhere(function ($query) use ($staleThreshold): void {
                        $query->where('estado', Server::STATUS_PROCESSING)
                            ->where(function ($query) use ($staleThreshold): void {
                                $query->whereNull('heartbeat_at')
                                    ->orWhere('heartbeat_at', '<', $staleThreshold);
                            });
                    });
            })
            ->where('intentos', $server->intentos)
            ->update([
                'estado' => Server::STATUS_PROCESSING,
                'intentos' => $server->intentos + 1,
                'started_at' => now(),
                'heartbeat_at' => now(),
                'finished_at' => null,
                'processing_token' => $this->processingToken,
                'error' => null,
            ]);

        return $claimed === 1 ? $server->refresh() : null;
    }

    private function isInvalidArchive(Throwable $e): bool
    {
        return $e instanceof InvalidArgumentException
            || str_contains($e->getMessage(), 'level.dat');
    }

    private function markFinalFailure(Server $server, Throwable $e): void
    {
        Log::warning('Mundo rechazado por archivo inválido.', [
            'server_id' => $server->id,
            'error' => $e->getMessage(),
        ]);

        $originalPaths = [$server->ruta_original, $server->ruta];

        Server::query()
            ->whereKey($server->id)
            ->where('processing_token', $this->processingToken)
            ->update([
                'ruta' => null,
                'ruta_original' => null,
                'estado' => Server::STATUS_ERROR,
                'heartbeat_at' => null,
                'finished_at' => now(),
                'processing_token' => null,
                'error' => $e->getMessage(),
            ]);
        $this->deleteOriginal($originalPaths);

        Notification::send(
            new AnonymousNotifiable,
            new WorldStatusNotification(
                $server,
                'error',
                "El mundo '{$server->id}' ha tenido un error.",
                $e->getMessage(),
            ),
        );
    }

    private function handleFailure(Server $server, Throwable $e): void
    {
        Log::error('Error procesando el mundo.', [
            'server_id' => $server->id,
            'attempt' => $server->intentos,
            'error' => $e->getMessage(),
        ]);

        if ($server->intentos >= $this->tries) {
            // failed() marcará el error definitivo y avisará por Discord.
            Server::query()
                ->whereKey($server->id)
                ->where('processing_token', $this->processingToken)
                ->update([
                    'heartbeat_at' => null,
                    'error' => $e->getMessage(),
                ]);

            return;
        }

        // Vuelve a pendiente para el reintento, conservando el original.
        Server::query()
            ->whereKey($server->id)
            ->where('processing_token', $this->processingToken)
            ->update([
                'estado' => Server::STATUS_PENDING,
                'heartbeat_at' => null,
                'processing_token' => null,
                'error' => $e->getMessage(),
            ]);
    }

    private function markExhausted(Server $server): void
    {
        if ($server->isError()) {
            return;
        }

        $originalPaths = [$server->ruta_original, $server->ruta];

        $server->forceFill([
            'ruta' => null,
            'ruta_original' => null,
            'estado' => Server::STATUS_ERROR,
            'heartbeat_at' => null,
            'finished_at' => now(),
            'processing_token' => null,
            'error' => $server->error ?: 'Se agotaron los intentos de procesado.',
        ])->save();
        $this->deleteOriginal($originalPaths);
    }

    /**
     * En error definitivo el original se borra al instante: conservarlo solo
     * ocupaba disco (en producción pesan ~0,7 GB de media).
     *
     * @param  array<int, string|null>  $paths
     */
    private function deleteOriginal(array $paths): void
    {
        app(WorldProcessor::class)->deleteOriginal($paths);
    }

    private function touchHeartbeat(Server $server): void
    {
        Server::query()
            ->whereKey($server->id)
            ->where('processing_token', $this->processingToken)
            ->update(['heartbeat_at' => now()]);
    }

    /**
     * Heartbeat periódico también durante el snap() de Thanos, que puede
     * durar minutos sin pasar por nuestro código.
     *
     * Se hace con un proceso auxiliar separado: SIGALRM es del worker de
     * Laravel (timeout del job) y un hijo fork() interfería con los sockets
     * de Taskmaster, dejando el snap() colgado en workers de larga duración.
     */
    private function startHeartbeat(Server $server): void
    {
        if (! config('worlds.heartbeat_enabled')) {
            return;
        }

        $process = proc_open(
            [
                PHP_BINARY,
                base_path('artisan'),
                'worlds:heartbeat',
                (string) $server->id,
                (string) $this->processingToken,
                (string) getmypid(),
            ],
            [
                ['file', '/dev/null', 'r'],
                ['file', '/dev/null', 'w'],
                // Los errores a un log: si el heartbeat muere, que se vea
                // por qué en vez de diagnosticar a ciegas.
                ['file', storage_path('logs/heartbeat.log'), 'a'],
            ],
            $pipes,
            base_path(),
        );

        if (is_resource($process)) {
            $this->heartbeatProcess = $process;
        }
    }

    private function stopHeartbeat(): void
    {
        if (! is_resource($this->heartbeatProcess)) {
            return;
        }

        proc_terminate($this->heartbeatProcess);
        proc_close($this->heartbeatProcess);
        $this->heartbeatProcess = null;
    }
}
