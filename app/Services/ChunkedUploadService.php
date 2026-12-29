<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/**
 * Subida por chunks compatible con el frontend oficial.
 *
 * Mejoras frente a la versión anterior: se valida el identificador y los
 * metadatos (antes se usaban tal cual en rutas), el ensamblado se hace en
 * streaming a un fichero nuevo (antes en modo append, duplicando contenido si
 * se reintentaba el último chunk) y si falta un chunk no se borra lo ya
 * subido, para poder reintentarlo.
 */
class ChunkedUploadService
{
    /**
     * Guarda un chunk y, si es el último, ensambla el archivo completo.
     *
     * @return array{complete: bool, path?: string, file_name?: string}
     */
    public function storeChunk(
        string $uploadId,
        string $fileName,
        int $chunkIndex,
        int $totalChunks,
        bool $isLastChunk,
        UploadedFile $chunk,
    ): array {
        $this->validateMetadata($uploadId, $fileName, $chunkIndex, $totalChunks);

        if (! $chunk->isValid()) {
            throw new InvalidArgumentException('Error en la subida del chunk: código '.$chunk->getError());
        }

        if ($chunk->getSize() > (int) config('worlds.max_chunk_bytes')) {
            throw new InvalidArgumentException('El chunk supera el tamaño máximo permitido.');
        }

        $directory = $this->uploadDirectory($uploadId);
        File::ensureDirectoryExists($directory, 0755);

        $lock = fopen($directory.'/.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('No se pudo bloquear la subida por chunks.');
        }

        try {
            $this->assertMetadataMatches($directory, $fileName, $totalChunks);

            $assembledPath = $directory.'/assembled';
            if (File::exists($assembledPath)) {
                return ['complete' => true, 'path' => $assembledPath, 'file_name' => $fileName];
            }

            $temporaryChunkPath = $directory.'/chunk_'.$chunkIndex.'.'.bin2hex(random_bytes(6)).'.tmp';
            $chunk->move($directory, basename($temporaryChunkPath));
            rename($temporaryChunkPath, $directory.'/chunk_'.$chunkIndex.'.part');

            // Los chunks pueden llegar en paralelo y en cualquier orden:
            // ensambla el que complete el conjunto. Solo si el cliente
            // marca este como último y aún faltan, es un error (flujo
            // secuencial antiguo).
            for ($i = 0; $i < $totalChunks; $i++) {
                if (! File::exists($directory.'/chunk_'.$i.'.part')) {
                    if ($isLastChunk) {
                        throw new InvalidArgumentException("Falta el chunk {$i}");
                    }

                    return ['complete' => false];
                }
            }

            $this->assemble($directory, $totalChunks, $assembledPath);

            for ($i = 0; $i < $totalChunks; $i++) {
                File::delete($directory.'/chunk_'.$i.'.part');
            }

            return ['complete' => true, 'path' => $assembledPath, 'file_name' => $fileName];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function discard(string $uploadId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uploadId) === 1) {
            File::deleteDirectory($this->uploadDirectory($uploadId));
        }
    }

    /**
     * Borra subidas por chunks abandonadas más viejas que el TTL configurado.
     */
    public function cleanupAbandoned(): int
    {
        $base = storage_path('app/private/chunks');
        if (! File::isDirectory($base)) {
            return 0;
        }

        $threshold = now()->subHours((int) config('worlds.chunk_ttl_hours'))->timestamp;
        $deleted = 0;

        foreach (File::directories($base) as $directory) {
            if (File::lastModified($directory) < $threshold) {
                File::deleteDirectory($directory);
                $deleted++;
            }
        }

        return $deleted;
    }

    private function validateMetadata(string $uploadId, string $fileName, int $chunkIndex, int $totalChunks): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $uploadId) !== 1) {
            throw new InvalidArgumentException('uploadId no válido.');
        }

        if ($fileName === '' || str_contains($fileName, '/') || str_contains($fileName, '\\')) {
            throw new InvalidArgumentException('fileName no válido.');
        }

        if ($totalChunks < 1 || $totalChunks > (int) config('worlds.max_chunks')) {
            throw new InvalidArgumentException('totalChunks no válido.');
        }

        if ($chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            throw new InvalidArgumentException('chunkIndex no válido.');
        }
    }

    private function assertMetadataMatches(string $directory, string $fileName, int $totalChunks): void
    {
        $metadataPath = $directory.'/metadata.json';

        if (! File::exists($metadataPath)) {
            File::put($metadataPath, json_encode([
                'file_name' => $fileName,
                'total_chunks' => $totalChunks,
                'created_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR));

            return;
        }

        $metadata = json_decode(File::get($metadataPath), true);
        if (($metadata['file_name'] ?? null) !== $fileName || (int) ($metadata['total_chunks'] ?? 0) !== $totalChunks) {
            throw new InvalidArgumentException('Los metadatos del chunk no coinciden con la subida.');
        }
    }

    private function assemble(string $directory, int $totalChunks, string $assembledPath): void
    {
        $temporaryPath = $assembledPath.'.'.bin2hex(random_bytes(6)).'.tmp';
        $output = fopen($temporaryPath, 'wb');
        if ($output === false) {
            throw new RuntimeException('No se pudo crear el archivo ensamblado.');
        }

        $totalBytes = 0;
        $maxBytes = (int) config('worlds.max_upload_bytes');

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $input = fopen($directory.'/chunk_'.$i.'.part', 'rb');
                if ($input === false) {
                    throw new RuntimeException("No se pudo leer el chunk {$i}.");
                }

                try {
                    while (! feof($input)) {
                        $buffer = fread($input, 1024 * 1024);
                        if ($buffer === false) {
                            throw new RuntimeException("No se pudo leer el chunk {$i}.");
                        }
                        if ($buffer === '') {
                            continue;
                        }

                        $totalBytes += strlen($buffer);
                        if ($totalBytes > $maxBytes) {
                            throw new InvalidArgumentException('El archivo supera el tamaño máximo permitido.');
                        }

                        fwrite($output, $buffer);
                    }
                } finally {
                    fclose($input);
                }
            }
        } catch (\Throwable $e) {
            fclose($output);
            File::delete($temporaryPath);
            throw $e;
        }

        fclose($output);
        rename($temporaryPath, $assembledPath);
    }

    private function uploadDirectory(string $uploadId): string
    {
        return storage_path('app/private/chunks/'.$uploadId);
    }
}
