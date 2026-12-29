<?php

namespace App\Services;

use MaxMind\Db\Reader;
use Throwable;

/**
 * País de una IP con la base de datos local DB-IP Country Lite (MMDB,
 * gratuita CC BY 4.0, ~8 MB), descargada al construir la imagen Docker.
 * La IP no sale del servidor. Si el fichero no está o la IP es privada,
 * devuelve null y la subida sigue igual.
 *
 * Datos de geolocalización por DB-IP.com (https://db-ip.com).
 */
class GeoIpCountryResolver
{
    private ?Reader $reader = null;

    private bool $readerTried = false;

    /**
     * @return array{code: string, name: ?string}|null
     */
    public function countryForIp(?string $ip): ?array
    {
        if (! $ip || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        $reader = $this->reader();
        if ($reader === null) {
            return null;
        }

        try {
            $record = $reader->get($ip);
        } catch (Throwable) {
            return null;
        }

        $code = $record['country']['iso_code'] ?? null;
        if (! is_string($code) || $code === '') {
            return null;
        }

        return [
            'code' => $code,
            'name' => $record['country']['names']['es'] ?? $record['country']['names']['en'] ?? null,
        ];
    }

    private function reader(): ?Reader
    {
        if ($this->readerTried) {
            return $this->reader;
        }
        $this->readerTried = true;

        $path = (string) config('worlds.geoip_database_path');
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        try {
            $this->reader = new Reader($path);
        } catch (Throwable) {
            $this->reader = null;
        }

        return $this->reader;
    }
}
