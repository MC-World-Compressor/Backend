<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Extracción segura de ZIP/TAR/TAR.GZ.
 *
 * No se usa extractTo() a ciegas: cada entrada se valida (sin rutas
 * absolutas, sin "..", sin enlaces simbólicos) y se aplican límites de
 * número de ficheros y de tamaño descomprimido.
 */
class ArchiveExtractor
{
    public function extract(string $archivePath, string $extension, string $destination): void
    {
        File::ensureDirectoryExists($destination, 0755);

        match ($extension) {
            'zip' => $this->extractZip($archivePath, $destination),
            'tar', 'tar.gz' => $this->extractTar($archivePath, $destination),
            default => throw new InvalidArgumentException('Tipo de archivo no soportado.'),
        };
    }

    /**
     * Busca el directorio del mundo (el que contiene level.dat), prefiriendo
     * el más superficial.
     */
    public function findWorldDirectory(string $extractionPath): ?string
    {
        $queue = [[$extractionPath, 0]];

        while ($queue !== []) {
            [$directory, $depth] = array_shift($queue);

            if (File::isFile($directory.'/level.dat')) {
                return $directory;
            }

            if ($depth >= 4) {
                continue;
            }

            foreach (File::directories($directory) as $subdirectory) {
                $queue[] = [$subdirectory, $depth + 1];
            }
        }

        return null;
    }

    private function extractZip(string $archivePath, string $destination): void
    {
        $zip = new ZipArchive;
        if ($zip->open($archivePath) !== true) {
            throw new InvalidArgumentException('No se pudo abrir el archivo ZIP.');
        }

        try {
            if ($zip->numFiles > (int) config('worlds.max_extracted_files')) {
                throw new InvalidArgumentException('El archivo contiene demasiados ficheros.');
            }

            $totalBytes = 0;
            $maxBytes = (int) config('worlds.max_extracted_bytes');

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }

                $relativePath = $this->safeRelativePath($stat['name']);
                if ($relativePath === null) {
                    continue;
                }

                if (str_ends_with($stat['name'], '/')) {
                    File::ensureDirectoryExists($destination.'/'.$relativePath, 0755);

                    continue;
                }

                // Enlaces simbólicos dentro del ZIP: se ignoran.
                $operatingSystem = null;
                $attributes = null;
                if ($zip->getExternalAttributesIndex($i, $operatingSystem, $attributes)
                    && $attributes !== null
                    && (($attributes >> 16) & 0o170000) === 0o120000) {
                    continue;
                }

                $totalBytes += (int) $stat['size'];
                if ($totalBytes > $maxBytes) {
                    throw new InvalidArgumentException('El mundo descomprimido supera el tamaño máximo permitido.');
                }

                $targetPath = $destination.'/'.$relativePath;
                File::ensureDirectoryExists(dirname($targetPath), 0755);

                $input = $zip->getStream($stat['name']);
                if ($input === false) {
                    throw new RuntimeException('No se pudo extraer un fichero del ZIP.');
                }

                try {
                    $this->copyStream($input, $targetPath);
                } finally {
                    fclose($input);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function extractTar(string $archivePath, string $destination): void
    {
        try {
            $phar = new PharData($archivePath);
        } catch (\Throwable) {
            throw new InvalidArgumentException('No se pudo abrir el archivo TAR.');
        }

        $totalBytes = 0;
        $fileCount = 0;
        $maxBytes = (int) config('worlds.max_extracted_bytes');
        $maxFiles = (int) config('worlds.max_extracted_files');
        $basePath = rtrim(str_replace('\\', '/', $phar->getPath()), '/');

        $iterator = new RecursiveIteratorIterator($phar, RecursiveIteratorIterator::SELF_FIRST);

        foreach ($iterator as $file) {
            /** @var \PharFileInfo $file */
            $path = str_replace('\\', '/', $file->getPathname());
            $relativePath = $this->safeRelativePath(Str::after($path, $basePath.'/'));

            if ($relativePath === null || $file->isLink()) {
                continue;
            }

            if ($file->isDir()) {
                File::ensureDirectoryExists($destination.'/'.$relativePath, 0755);

                continue;
            }

            $fileCount++;
            $totalBytes += $file->getSize();
            if ($fileCount > $maxFiles || $totalBytes > $maxBytes) {
                throw new InvalidArgumentException('El mundo descomprimido supera los límites permitidos.');
            }

            $targetPath = $destination.'/'.$relativePath;
            File::ensureDirectoryExists(dirname($targetPath), 0755);

            $input = fopen($file->getPathname(), 'rb');
            if ($input === false) {
                throw new RuntimeException('No se pudo extraer un fichero del TAR.');
            }

            try {
                $this->copyStream($input, $targetPath);
            } finally {
                fclose($input);
            }
        }
    }

    private function safeRelativePath(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        $path = ltrim($path, '/');

        if ($path === '' || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return null;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return null;
            }
            $segments[] = $segment;
        }

        return $segments === [] ? null : implode('/', $segments);
    }

    /**
     * @param  resource  $input
     */
    private function copyStream($input, string $targetPath): void
    {
        $output = fopen($targetPath, 'wb');
        if ($output === false) {
            throw new RuntimeException('No se pudo escribir un fichero extraído.');
        }

        try {
            stream_copy_to_stream($input, $output);
        } finally {
            fclose($output);
        }
    }
}
