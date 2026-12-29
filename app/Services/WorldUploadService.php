<?php

namespace App\Services;

use App\Jobs\ProcessWorldJob;
use App\Models\Server;
use App\Notifications\WorldStatusNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class WorldUploadService
{
    /**
     * Registra un mundo ya subido, lo guarda en el disco privado y encola su
     * procesado. Si el uploadId ya existía, devuelve el registro anterior
     * para que reintentar el último chunk no duplique el mundo.
     */
    public function createFromPath(
        string $sourcePath,
        string $originalName,
        array $clientInfo = [],
        ?string $uploadId = null,
        bool $moveSource = false,
    ): Server {
        if ($uploadId !== null && $existing = Server::query()->where('upload_id', $uploadId)->first()) {
            return $existing;
        }

        if (! File::isFile($sourcePath)) {
            throw new RuntimeException('No se encontró el archivo subido.');
        }

        $sizeBytes = File::size($sourcePath);
        if ($sizeBytes <= 0) {
            throw new InvalidArgumentException('El archivo subido está vacío.');
        }
        if ($sizeBytes > (int) config('worlds.max_upload_bytes')) {
            throw new InvalidArgumentException('El archivo supera el tamaño máximo permitido.');
        }

        [$baseName, $extension] = self::splitArchiveName($originalName);
        $storedName = Str::slug($baseName).'_'.Str::random(10).'.'.$extension;
        $storedPath = 'mundos_pendientes/'.$storedName;
        $destination = Storage::disk('local')->path($storedPath);

        File::ensureDirectoryExists(dirname($destination), 0755);

        if ($moveSource) {
            if (! rename($sourcePath, $destination)) {
                throw new RuntimeException('No se pudo guardar el archivo del mundo en el servidor.');
            }
        } elseif (! copy($sourcePath, $destination)) {
            throw new RuntimeException('No se pudo guardar el archivo del mundo en el servidor.');
        }

        try {
            $server = Server::create([
                'ruta' => $storedPath,
                'ruta_original' => $storedPath,
                'nombre_original' => basename($originalName),
                'estado' => Server::STATUS_PENDING,
                'fecha_expiracion' => now()->addDay(),
                'tamano_inicio' => $sizeBytes / (1024 * 1024),
                ...array_intersect_key($clientInfo, array_flip([
                    'ip', 'user_agent', 'device_type', 'os', 'browser',
                    'browser_version', 'country_code', 'country_name',
                    'accept_language',
                ])),
                'upload_id' => $uploadId,
                'intentos' => 0,
            ]);
        } catch (\Throwable $e) {
            File::delete($destination);
            throw $e;
        }

        ProcessWorldJob::dispatch($server->id);

        Notification::send(
            new AnonymousNotifiable,
            new WorldStatusNotification($server, 'subido', 'Archivo subido y en cola de procesado.'),
        );

        return $server;
    }

    /**
     * Separa nombre y extensión admitida (zip, tar o tar.gz).
     *
     * @return array{0: string, 1: string}
     */
    public static function splitArchiveName(string $originalName): array
    {
        $fileName = basename(str_replace('\\', '/', $originalName));
        $lower = Str::lower($fileName);

        foreach (['tar.gz', 'zip', 'tar'] as $extension) {
            if (Str::endsWith($lower, '.'.$extension)) {
                $baseName = substr($fileName, 0, -strlen($extension) - 1);
                if ($baseName === '') {
                    break;
                }

                return [$baseName, $extension];
            }
        }

        throw new InvalidArgumentException('Solo se admiten archivos .zip, .tar o .tar.gz.');
    }
}
