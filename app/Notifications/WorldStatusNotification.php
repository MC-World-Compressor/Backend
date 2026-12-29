<?php

namespace App\Notifications;

use App\Channels\DiscordWebhookChannel;
use Illuminate\Notifications\Notification;

class WorldStatusNotification extends Notification
{
    public function __construct(
        protected int|string|null $worldId,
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
     * @return array<string, mixed>
     */
    public function toDiscordWebhook(mixed $notifiable): array
    {
        $worldIdentifier = $this->worldId ?: 'Desconocido';

        [$title, $color] = match ($this->statusType) {
            'subido' => ['📤 Mundo Subido: '.$worldIdentifier, 0x3498DB],
            'procesando' => ['⏳ Procesando Mundo: '.$worldIdentifier, 0x2980B9],
            'listo' => ['✅ Mundo Procesado: '.$worldIdentifier, 0x2ECC71],
            'error' => ['❌ Error en Mundo: '.$worldIdentifier, 0xE74C3C],
            'expirado' => ['⏰ Mundo Expirado: '.$worldIdentifier, 0xF39C12],
            'recuperado' => ['♻️ Mundo Recuperado: '.$worldIdentifier, 0xF39C12],
            default => ['Actualización del Mundo', 0x7289DA],
        };

        $embed = [
            'title' => $title,
            'description' => $this->messageText,
            'color' => $color,
            'timestamp' => now()->toIso8601String(),
            'footer' => ['text' => config('app.name', 'MCWCompressor')],
        ];

        if ($this->detailsText) {
            $embed['fields'][] = [
                'name' => $this->statusType === 'error' ? 'Detalles del Error' : 'Detalles Adicionales',
                'value' => mb_substr($this->detailsText, 0, 1000),
                'inline' => false,
            ];
        }

        return [
            'embeds' => [$embed],
            'username' => config('app.name').' Notificaciones',
        ];
    }
}
