<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Datos del cliente que sube un mundo, para uso interno (base de datos y
 * aviso de Discord). Nunca se devuelven en la API pública.
 */
class ClientInfo
{
    public function __construct(private GeoIpCountryResolver $geoIp) {}

    /**
     * @return array<string, ?string>
     */
    public function fromRequest(Request $request): array
    {
        $ip = $request->ip();
        $userAgent = $request->userAgent();
        $country = $this->geoIp->countryForIp($ip);

        return [
            'ip' => $ip,
            'user_agent' => $userAgent ? mb_substr($userAgent, 0, 1000) : null,
            'device_type' => self::deviceType($userAgent),
            'os' => self::operatingSystem($userAgent),
            'browser' => self::browser($userAgent)[0],
            'browser_version' => self::browser($userAgent)[1],
            'country_code' => $country['code'] ?? null,
            'country_name' => $country['name'] ?? null,
            'accept_language' => $request->header('Accept-Language')
                ? mb_substr((string) $request->header('Accept-Language'), 0, 255)
                : null,
        ];
    }

    public static function deviceType(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }
        if (preg_match('/bot|crawl|spider|slurp|curl|wget|python|http-client/i', $userAgent)) {
            return 'bot';
        }
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $userAgent)
            || (str_contains($userAgent, 'Android') && ! str_contains($userAgent, 'Mobile'))) {
            return 'tablet';
        }
        if (preg_match('/Mobile|iPhone|iPod|Android|webOS|BlackBerry|IEMobile|Opera Mini/i', $userAgent)) {
            return 'móvil';
        }

        return 'escritorio';
    }

    public static function operatingSystem(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/Windows NT 10/', $userAgent) => 'Windows 10/11',
            str_contains($userAgent, 'Windows') => 'Windows',
            (bool) preg_match('/Android ([\d.]+)/', $userAgent, $m) => 'Android '.$m[1],
            (bool) preg_match('/(?:iPhone|iPad|iPod).*OS ([\d_]+)/', $userAgent, $m) => 'iOS '.str_replace('_', '.', $m[1]),
            str_contains($userAgent, 'Mac OS X') => 'macOS',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };
    }

    /**
     * @return array{0: ?string, 1: ?string} navegador y versión mayor
     */
    public static function browser(?string $userAgent): array
    {
        if (! $userAgent) {
            return [null, null];
        }

        // El orden importa: Edge/Opera/Samsung también llevan "Chrome".
        $patterns = [
            'Edge' => '/Edg(?:A|iOS)?\/([\d.]+)/',
            'Opera' => '/OPR\/([\d.]+)/',
            'Samsung Internet' => '/SamsungBrowser\/([\d.]+)/',
            'Firefox' => '/(?:Firefox|FxiOS)\/([\d.]+)/',
            'Chrome' => '/(?:Chrome|CriOS)\/([\d.]+)/',
            'Safari' => '/Version\/([\d.]+).*Safari/',
        ];

        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent, $m)) {
                return [$name, explode('.', $m[1])[0]];
            }
        }

        return [null, null];
    }
}
