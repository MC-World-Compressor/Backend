<?php

namespace App\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiscordWebhookChannel
{
    /**
     * Envía la notificación al webhook de Discord.
     *
     * Un fallo de Discord nunca debe tumbar una subida ni un procesado, así
     * que cualquier error se registra y se traga aquí.
     */
    public function send(mixed $notifiable, Notification $notification): void
    {
        $webhookUrl = config('services.discord.notifications_webhook');

        if (! $webhookUrl) {
            return;
        }

        try {
            $response = Http::timeout(5)->post($webhookUrl, $notification->toDiscordWebhook($notifiable));

            if (! $response->successful()) {
                Log::warning('No se pudo enviar la notificación de Discord.', [
                    'status' => $response->status(),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('No se pudo enviar la notificación de Discord.', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
