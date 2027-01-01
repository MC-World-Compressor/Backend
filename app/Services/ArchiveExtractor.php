<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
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
            'tar', 'tar.gz' => $this->extractTar($archivePath, $extension, $destination),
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

    /**
     * Extracción TAR/TAR.GZ en streaming, bloque a bloque.
     *
     * Antes se usaba PharData, que carga el índice (y en .tar.gz el tar
     * descomprimido) en memoria: un mundo de 2,38 GB agotaba el límite de
     * 1 GB del worker, el job moría con un fatal y la recuperación lo
     * reintentaba en bucle. Aquí la memoria es constante sea cual sea el
     * tamaño del archivo.
     */
    private function extractTar(string $archivePath, string $extension, string $destination): void
    {
        $input = $extension === 'tar.gz'
            ? @gzopen($archivePath, 'rb')
            : @fopen($archivePath, 'rb');

        if ($input === false) {
            throw new InvalidArgumentException('No se pudo abrir el archivo TAR.');
        }

        $totalBytes = 0;
        $fileCount = 0;
        $maxBytes = (int) config('worlds.max_extracted_bytes');
        $maxFiles = (int) config('worlds.max_extracted_files');
        $longName = null;
        $paxPath = null;

        try {
            while (true) {
                $header = $this->readExact($input, 512);
                if ($header === '' || trim($header, "\0") === '') {
                    break; // Fin del archivo (bloques a cero).
                }
                if (strlen($header) < 512) {
                    throw new InvalidArgumentException('No se pudo abrir el archivo TAR.');
                }

                $name = rtrim(substr($header, 0, 100), "\0");
                $prefix = rtrim(substr($header, 345, 155), "\0");
                if ($prefix !== '') {
                    $name = $prefix.'/'.$name;
                }
                $size = $this->tarSize(substr($header, 124, 12));
                $type = $header[156];
                $paddedSize = intdiv($size + 511, 512) * 512;

                // Nombre largo GNU ('L') y cabeceras PAX ('x'/'g'): el
                // contenido es metadato para la siguiente entrada.
                if ($type === 'L' || $type === 'x' || $type === 'g') {
                    $data = $this->readExact($input, $paddedSize);
                    if ($type === 'L') {
                        $longName = rtrim(substr($data, 0, $size), "\0");
                    } elseif ($type === 'x') {
                        $paxPath = $this->paxPath(substr($data, 0, $size)) ?? $paxPath;
                    }

                    continue;
                }

                $entryName = $paxPath ?? $longName ?? $name;
                $longName = null;
                $paxPath = null;
                $relativePath = $this->safeRelativePath($entryName);

                // Solo ficheros normales ('0' o '\0') y directorios ('5').
                // Enlaces y demás tipos se saltan sin extraer.
                if ($relativePath === null || ! in_array($type, ['0', "\0", '5'], true)) {
                    $this->skipExact($input, $paddedSize);

                    continue;
                }

                if ($type === '5') {
                    File::ensureDirectoryExists($destination.'/'.$relativePath, 0755);
                    $this->skipExact($input, $paddedSize);

                    continue;
                }

                $fileCount++;
                $totalBytes += $size;
                if ($fileCount > $maxFiles || $totalBytes > $maxBytes) {
                    throw new InvalidArgumentException('El mundo descomprimido supera los límites permitidos.');
                }

                $targetPath = $destination.'/'.$relativePath;
                File::ensureDirectoryExists(dirname($targetPath), 0755);
                $output = fopen($targetPath, 'wb');
                if ($output === false) {
                    throw new RuntimeException('No se pudo escribir un fichero extraído.');
                }

                try {
                    $remaining = $size;
                    while ($remaining > 0) {
                        $chunk = $this->readExact($input, min(1024 * 1024, $remaining));
                        if ($chunk === '') {
                            throw new InvalidArgumentException('No se pudo abrir el archivo TAR.');
                        }
                        fwrite($output, $chunk);
                        $remaining -= strlen($chunk);
                    }
                } finally {
                    fclose($output);
                }

                $this->skipExact($input, $paddedSize - $size);
            }
        } finally {
            fclose($input);
        }
    }

    /**
     * Tamaño de una entrada TAR: octal ASCII, o binario base-256 si el
     * primer bit está activo (ficheros de más de 8 GB).
     */
    private function tarSize(string $field): int
    {
        if ((ord($field[0]) & 0x80) !== 0) {
            $size = ord($field[0]) & 0x7F;
            for ($i = 1; $i < strlen($field); $i++) {
                $size = ($size << 8) | ord($field[$i]);
            }

            return $size;
        }

        return (int) octdec(trim($field, " \0"));
    }

    /**
     * Ruta de una cabecera PAX ("<len> path=<ruta>\n..."), si la trae.
     */
    private function paxPath(string $data): ?string
    {
        $offset = 0;
        while ($offset < strlen($data)) {
            $space = strpos($data, ' ', $offset);
            if ($space === false) {
                break;
            }
            $length = (int) substr($data, $offset, $space - $offset);
            if ($length <= 0) {
                break;
            }
            $record = substr($data, $space + 1, $length - ($space - $offset) - 1);
            if (str_starts_with($record, 'path=')) {
                return rtrim(substr($record, 5), "\n");
            }
            $offset += $length;
        }

        return null;
    }

    /**
     * Lee exactamente $length bytes o menos si se acaba el flujo.
     *
     * @param  resource  $input
     */
    private function readExact($input, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($input)) {
            $chunk = fread($input, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    /**
     * @param  resource  $input
     */
    private function skipExact($input, int $length): void
    {
        $remaining = $length;
        while ($remaining > 0) {
            $chunk = fread($input, min(1024 * 1024, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $remaining -= strlen($chunk);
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
