<?php

namespace App\Services;

use App\Models\Server;
use Aternos\IO\System\Directory\Directory;
use Aternos\Thanos\Pattern\Factory\ForceLoadedChunkPatternFactory;
use Aternos\Thanos\Pattern\InhabitedTimePattern;
use Aternos\Thanos\Thanos;
use Aternos\Thanos\World\World;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Procesa un mundo: extrae, pasa Thanos 4 como librería y reempaqueta.
 *
 * El original vive en el disco privado; solo el resultado queda en el disco
 * público, con un nombre no adivinable, para mantener la misma download_url
 * que espera el frontend.
 */
class WorldProcessor
{
    public function __construct(
        protected ArchiveExtractor $extractor,
    ) {}

    /**
     * @param  null|callable(): void  $heartbeat
     * @return array{path: string, size_mb: float, removed_chunks: int}
     */
    public function process(Server $server, ?callable $heartbeat = null): array
    {
        [$originalPath, $extension] = $this->resolveOriginal($server);

        $workDirectory = storage_path('app/private/temp/'.$server->id.'-'.Str::uuid());
        $extractionPath = $workDirectory.'/extracted';
        $optimizedPath = $workDirectory.'/optimized';
        File::ensureDirectoryExists($extractionPath, 0755);
        File::ensureDirectoryExists($optimizedPath, 0755);

        try {
            $this->extractor->extract($originalPath, $extension, $extractionPath);
            $heartbeat && $heartbeat();

            $worldPath = $this->extractor->findWorldDirectory($extractionPath);
            if ($worldPath === null) {
                throw new RuntimeException('No se pudo encontrar el directorio del mundo (con level.dat).');
            }

            // Mismos patrones que el CLI de Thanos: conservar chunks
            // force-loaded y los habitados alguna vez (InhabitedTime > 0).
            $thanos = new Thanos(
                [
                    new ForceLoadedChunkPatternFactory,
                    new InhabitedTimePattern(0, false),
                ],
                max(1, (int) config('worlds.thanos_workers')),
            );

            $removedChunks = $thanos->snap(World::open($worldPath), new Directory($optimizedPath));
            $heartbeat && $heartbeat();

            if (File::allFiles($optimizedPath) === []) {
                throw new RuntimeException('La optimización con Thanos no produjo un mundo de salida.');
            }

            $rootFolder = $worldPath === $extractionPath
                ? $this->outputRootFolder($server)
                : basename($worldPath);

            $temporaryZip = $workDirectory.'/result.zip';
            $this->zipDirectory($optimizedPath, $temporaryZip, $rootFolder);
            $heartbeat && $heartbeat();

            $finalName = Str::slug($this->outputRootFolder($server)).'_'.Str::random(10).'_compressed.zip';
            $finalPath = 'mundos_procesados/'.$finalName;
            $finalAbsolutePath = Storage::disk('public')->path($finalPath);
            File::ensureDirectoryExists(dirname($finalAbsolutePath), 0755);

            if (! rename($temporaryZip, $finalAbsolutePath)) {
                throw new RuntimeException('No se pudo guardar el mundo procesado.');
            }

            return [
                'path' => $finalPath,
                'size_mb' => File::size($finalAbsolutePath) / (1024 * 1024),
                'removed_chunks' => $removedChunks,
            ];
        } finally {
            File::deleteDirectory($workDirectory);
        }
    }

    /**
     * Borra el archivo original una vez procesado con éxito.
     */
    /**
     * @param  array<int, string|null>  $paths  Rutas del original capturadas
     *                                          antes de guardar el resultado.
     */
    public function deleteOriginal(array $paths): void
    {
        foreach (array_filter(array_unique($paths)) as $path) {
            Storage::disk('local')->delete($path);
            Storage::disk('public')->delete($path);
        }
    }

    /**
     * Localiza el original, incluido el caso heredado de producción donde
     * los pendientes antiguos están en el disco público.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveOriginal(Server $server): array
    {
        $candidates = array_filter([$server->ruta_original, $server->ruta]);

        foreach ($candidates as $candidate) {
            foreach (['local', 'public'] as $disk) {
                if (Storage::disk($disk)->exists($candidate)) {
                    [, $extension] = WorldUploadService::splitArchiveName($candidate);

                    return [Storage::disk($disk)->path($candidate), $extension];
                }
            }
        }

        throw new RuntimeException('El archivo original no se encontró en el servidor.');
    }

    private function outputRootFolder(Server $server): string
    {
        $name = $server->nombre_original ?: basename((string) ($server->ruta_original ?: $server->ruta ?: 'world.zip'));

        try {
            [$baseName] = WorldUploadService::splitArchiveName($name);
        } catch (\Throwable) {
            $baseName = pathinfo($name, PATHINFO_FILENAME);
        }

        return Str::slug($baseName) ?: 'world';
    }

    private function zipDirectory(string $directory, string $zipPath, string $rootFolder): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo ZIP de salida.');
        }

        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($files as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $relativePath = Str::after($file->getPathname(), $directory.'/');
                $zip->addFile($file->getPathname(), $rootFolder.'/'.$relativePath);
            }
        } finally {
            $zip->close();
        }
    }
}
