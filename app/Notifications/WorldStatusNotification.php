<?php

namespace App\Notifications;

use App\Channels\DiscordWebhookChannel;
use App\Models\Server;
use Illuminate\Notifications\Notification;

class WorldStatusNotification extends Notification
{
    public function __construct(
        protected Server $server,
        protected string $statusType,
        protected string $messageText,
        protected ?string $detailsText = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return [DiscordWebhookChannel::class];
    }

    /**
     * Aviso con los datos del mundo y del cliente que lo subió. La IP
     * completa no va en Discord, solo queda en la base de datos.
     *
     * @return array<string, mixed>
     */
    public function toDiscordWebhook(mixed $notifiable): array
    {
        $server = $this->server->fresh() ?? $this->server;
        $number = $server->id;

        [$label, $color] = match ($this->statusType) {
            'subido' => ['📤 Mundo Subido', 0x3498DB],
            'procesando' => ['⏳ Procesando Mundo', 0x2980B9],
            'listo' => ['✅ Mundo Procesado', 0x2ECC71],
            'error' => ['❌ Error en Mundo', 0xE74C3C],
            'expirado' => ['⏰ Mundo Expirado', 0xF39C12],
            'recuperado' => ['♻️ Mundo Recuperado', 0xF39C12],
            default => ['Actualización del Mundo', 0x7289DA],
        };

        $statusUrl = config('worlds.frontend_url').'/es/status/'.$server->publicId();

        // La información completa va solo en el aviso de subida. En el de
        // listo: caducidad (redondeada a la hora siguiente, como muestra
        // el frontend) y tamaños con el porcentaje. El resto, mínimos.
        $fields = [];

        if ($this->statusType === 'subido') {
            $fields[] = ['name' => 'Mundo', 'value' => '#'.$number, 'inline' => true];
            $fields[] = ['name' => 'Nombre', 'value' => mb_substr($server->nombre_original ?: 'Desconocido', 0, 200), 'inline' => true];
            $fields[] = ['name' => 'Tamaño inicial', 'value' => self::formatSize($server->tamano_inicio), 'inline' => true];

            $client = array_filter([
                $server->country_name
                    ? $server->country_name.($server->country_code ? " ({$server->country_code})" : '')
                    : $server->country_code,
                $server->device_type,
                $server->os,
                $server->browser ? trim($server->browser.' '.$server->browser_version) : null,
            ]);
            if ($client) {
                $fields[] = ['name' => 'Cliente', 'value' => implode(' · ', $client), 'inline' => false];
            }
        }

        if ($this->statusType === 'listo') {
            $fields[] = ['name' => 'Tamaño inicial', 'value' => self::formatSize($server->tamano_inicio), 'inline' => true];
            if ($server->tamano_final !== null) {
                $final = self::formatSize($server->tamano_final);
                if ($server->tamano_inicio > 0) {
                    $reduction = round((1 - $server->tamano_final / $server->tamano_inicio) * 100);
                    $final .= " (-{$reduction}%)";
                }
                $fields[] = ['name' => 'Tamaño final', 'value' => $final, 'inline' => true];
            }
            if ($server->fecha_expiracion) {
                $expiry = $server->fecha_expiracion->copy();
                if ($expiry->minute > 0 || $expiry->second > 0) {
                    $expiry->addHour()->minute(0)->second(0);
                }
                $fields[] = ['name' => 'Caduca', 'value' => $expiry->format('d/m/Y H:i'), 'inline' => true];
            }
        }

        $fields[] = ['name' => 'Estado del mundo', 'value' => $statusUrl, 'inline' => false];

        if ($this->detailsText) {
            $fields[] = [
                'name' => $this->statusType === 'error' ? 'Detalles del Error' : 'Detalles Adicionales',
                'value' => mb_substr($this->detailsText, 0, 1000),
                'inline' => false,
            ];
        }

        $embed = [
            'title' => $label.': #'.$number,
            'description' => $this->messageText,
            'url' => $statusUrl,
            'color' => $color,
            'fields' => $fields,
            'timestamp' => now()->toIso8601String(),
            'footer' => ['text' => config('app.name', 'MCWCompressor').' · Geolocalización por DB-IP.com'],
        ];

        return [
            'embeds' => [$embed],
            'username' => config('app.name').' Notificaciones',
        ];
    }

    private static function formatSize(?float $megabytes): string
    {
        if ($megabytes === null) {
            return 'Desconocido';
        }
        if ($megabytes >= 1024) {
            return number_format($megabytes / 1024, 2, ',', '.').' GB';
        }
        if ($megabytes >= 1) {
            return number_format($megabytes, 1, ',', '.').' MB';
        }

        return number_format($megabytes * 1024, 0, ',', '.').' KB';
    }
}
