<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Notifications\WorldStatusNotification;
use App\Services\ChunkedUploadService;
use Illuminate\Console\Command;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Limpieza periódica.
 *
 * Solo expira mundos ya listos: antes también expiraba pendientes y en
 * procesado si pasaba un día desde la subida, borrando el archivo aunque
 * estuviera en cola. Los atascados los trata worlds:recover-stuck.
 */
class CleanupExpiredWorlds extends Command
{
    protected $signature = 'servers:cleanup-expired';

    protected $description = 'Expira mundos listos caducados y limpia temporales y subidas abandonadas.';

    public function handle(ChunkedUploadService $chunkedUploads): int
    {
        $expired = Server::query()
            ->where('estado', Server::STATUS_READY)
            ->whereNotNull('fecha_expiracion')
            ->where('fecha_expiracion', '<=', now())
            ->get();

        foreach ($expired as $server) {
            if ($server->ruta) {
                Storage::disk('public')->delete($server->ruta);
            }

            $server->forceFill([
                'ruta' => null,
                'estado' => Server::STATUS_EXPIRED,
            ])->save();

            Log::info('Mundo expirado y archivo eliminado.', ['server_id' => $server->id]);

            Notification::send(
                new AnonymousNotifiable,
                new WorldStatusNotification($server->id, 'expirado', "El mundo '{$server->id}' se ha expirado."),
            );
        }

        // Red de seguridad: en error definitivo el original se borra al
        // instante; si alguno quedó (p. ej. heredado), se borra aquí.
        $oldErrors = Server::query()
            ->where('estado', 'like', 'error%')
            ->where(function ($query): void {
                $query->whereNotNull('ruta_original')
                    ->orWhereNotNull('ruta');
            })
            ->get();

        foreach ($oldErrors as $server) {
            foreach (array_filter(array_unique([$server->ruta_original, $server->ruta])) as $path) {
                Storage::disk('local')->delete($path);
                Storage::disk('public')->delete($path);
            }
            $server->forceFill(['ruta' => null, 'ruta_original' => null])->save();
        }

        $abandonedChunks = $chunkedUploads->cleanupAbandoned();
        $temporaryDirectories = $this->cleanupTemporaryDirectories();

        $this->info("Expirados: {$expired->count()}. Originales de errores: {$oldErrors->count()}. Subidas abandonadas: {$abandonedChunks}. Temporales: {$temporaryDirectories}.");

        return self::SUCCESS;
    }

    private function cleanupTemporaryDirectories(): int
    {
        $base = storage_path('app/private/temp');
        if (! File::isDirectory($base)) {
            return 0;
        }

        // Ningún procesado debería durar más que el timeout; se da margen.
        $threshold = now()->subSeconds((int) config('worlds.processing_timeout') + 3600)->timestamp;
        $deleted = 0;

        foreach (File::directories($base) as $directory) {
            if (File::lastModified($directory) < $threshold) {
                File::deleteDirectory($directory);
                $deleted++;
            }
        }

        return $deleted;
    }
}
