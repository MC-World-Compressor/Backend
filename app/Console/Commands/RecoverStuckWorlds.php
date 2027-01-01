<?php

namespace App\Console\Commands;

use App\Jobs\ProcessWorldJob;
use App\Models\Server;
use App\Notifications\WorldStatusNotification;
use Illuminate\Console\Command;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Rescata mundos que quedaron colgados porque la máquina o el worker
 * murieron a mitad de procesado, y redespacha pendientes sin job.
 *
 * Es la pieza que faltaba: antes un mundo en "procesando" bloqueaba la cola
 * para siempre aunque se reiniciara todo.
 */
class RecoverStuckWorlds extends Command
{
    protected $signature = 'worlds:recover-stuck';

    protected $description = 'Devuelve a la cola los mundos atascados en procesando y redespacha pendientes sin job.';

    public function handle(): int
    {
        $maxAttempts = max(1, (int) config('worlds.max_attempts'));
        $staleAfter = max(30, (int) config('worlds.heartbeat_stale_after'));
        $staleThreshold = now()->subSeconds($staleAfter);

        $stuck = Server::query()
            ->where('estado', Server::STATUS_PROCESSING)
            ->where(function ($query) use ($staleThreshold): void {
                $query->whereNull('heartbeat_at')
                    ->orWhere('heartbeat_at', '<', $staleThreshold);
            })
            ->get();

        foreach ($stuck as $server) {
            if ($server->intentos >= $maxAttempts) {
                foreach (array_filter(array_unique([$server->ruta_original, $server->ruta])) as $path) {
                    Storage::disk('local')->delete($path);
                    Storage::disk('public')->delete($path);
                }

                $server->forceFill([
                    'ruta' => null,
                    'ruta_original' => null,
                    'estado' => Server::STATUS_ERROR,
                    'heartbeat_at' => null,
                    'finished_at' => now(),
                    'processing_token' => null,
                    'error' => $server->error ?: 'Se agotaron los intentos de procesado.',
                ])->save();

                Log::warning('Mundo atascado sin intentos restantes, marcado como error.', [
                    'server_id' => $server->id,
                ]);

                Notification::send(
                    new AnonymousNotifiable,
                    new WorldStatusNotification(
                        $server,
                        'error',
                        "El mundo '{$server->id}' ha tenido un error.",
                        $server->error,
                    ),
                );

                continue;
            }

            $recovered = Server::query()
                ->whereKey($server->id)
                ->where('estado', Server::STATUS_PROCESSING)
                ->update([
                    'estado' => Server::STATUS_PENDING,
                    'heartbeat_at' => null,
                    'processing_token' => null,
                ]);

            if ($recovered === 1) {
                ProcessWorldJob::dispatch($server->id);

                Log::warning('Mundo atascado recuperado y devuelto a la cola.', [
                    'server_id' => $server->id,
                    'attempts' => $server->intentos,
                ]);

                Notification::send(
                    new AnonymousNotifiable,
                    new WorldStatusNotification(
                        $server,
                        'recuperado',
                        "El mundo '{$server->id}' estaba atascado y se ha devuelto a la cola.",
                    ),
                );
            }
        }

        // Pendientes antiguos sin job (p. ej. la máquina murió entre crear el
        // registro y encolar, o se perdió la cola): el job es único por
        // servidor, así que redespachar no duplica procesados.
        $orphanedPending = Server::query()
            ->where('estado', Server::STATUS_PENDING)
            ->where('fecha_creacion', '<', now()->subMinutes(2))
            ->where('intentos', '<', $maxAttempts)
            ->pluck('id');

        foreach ($orphanedPending as $serverId) {
            ProcessWorldJob::dispatch($serverId);
        }

        if ($stuck->isNotEmpty() || $orphanedPending->isNotEmpty()) {
            $this->info("Recuperados: {$stuck->count()} atascados, {$orphanedPending->count()} pendientes redespachados.");
        }

        return self::SUCCESS;
    }
}
