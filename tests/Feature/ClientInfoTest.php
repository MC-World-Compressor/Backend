<?php

namespace Tests\Feature;

use App\Models\Server;
use App\Notifications\WorldStatusNotification;
use App\Services\ClientInfo;
use App\Services\GeoIpCountryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class ClientInfoTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_agent_parsing(): void
    {
        $mobile = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.43 Mobile Safari/537.36';
        $this->assertSame('móvil', ClientInfo::deviceType($mobile));
        $this->assertSame('Android 14', ClientInfo::operatingSystem($mobile));
        $this->assertSame(['Chrome', '120'], ClientInfo::browser($mobile));

        $desktop = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91';
        $this->assertSame('escritorio', ClientInfo::deviceType($desktop));
        $this->assertSame('Windows 10/11', ClientInfo::operatingSystem($desktop));
        $this->assertSame(['Edge', '120'], ClientInfo::browser($desktop));

        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.2 Mobile/15E148 Safari/604.1';
        $this->assertSame('móvil', ClientInfo::deviceType($iphone));
        $this->assertSame('iOS 17.2', ClientInfo::operatingSystem($iphone));
        $this->assertSame(['Safari', '17'], ClientInfo::browser($iphone));
    }

    public function test_country_from_local_database_when_present(): void
    {
        if (! is_file(config('worlds.geoip_database_path'))) {
            $this->markTestSkipped('Sin base de datos DB-IP local.');
        }

        $resolver = new GeoIpCountryResolver;
        $this->assertSame('ES', $resolver->countryForIp('85.85.85.85')['code']);
        $this->assertNull($resolver->countryForIp('10.0.1.4'));
        $this->assertNull($resolver->countryForIp(null));
    }

    public function test_upload_stores_client_info_and_webhook_is_rich(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Notification::fake();

        $path = tempnam(sys_get_temp_dir(), 'world').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mundo/level.dat', 'fake');
        $zip->close();

        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.4'])
            ->withHeaders([
                'X-Forwarded-For' => '85.85.85.85',
                'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36',
                'Accept-Language' => 'es-ES,es;q=0.9',
            ])
            ->post('/api/subir', [
                'mundo_comprimido' => new UploadedFile($path, 'Mi Mundo.zip', 'application/zip', null, true),
            ]);

        $response->assertCreated();
        $server = Server::query()->where('uuid', $response->json('servidor_id'))->firstOrFail();

        // IP real tras el proxy, no la interna de Traefik.
        $this->assertSame('85.85.85.85', $server->ip);
        $this->assertSame('móvil', $server->device_type);
        $this->assertSame('Android 14', $server->os);
        $this->assertSame('Chrome', $server->browser);
        $this->assertStringStartsWith('es-ES', $server->accept_language);
        if (is_file(config('worlds.geoip_database_path'))) {
            $this->assertSame('ES', $server->country_code);
        }

        // Nada de esto sale en la API pública.
        $this->getJson('/api/estado/'.$server->uuid)
            ->assertOk()
            ->assertJsonMissing(['ip' => '85.85.85.85']);

        $payload = (new WorldStatusNotification($server, 'subido', 'Archivo subido.'))
            ->toDiscordWebhook(new AnonymousNotifiable);
        $embed = $payload['embeds'][0];

        $this->assertStringContainsString('#'.$server->id, $embed['title']);
        $this->assertStringEndsWith('/es/status/'.$server->uuid, $embed['url']);
        $fields = collect($embed['fields'])->pluck('value', 'name');
        $this->assertSame('Mi Mundo.zip', $fields['Nombre']);
        $this->assertStringContainsString('móvil', $fields['Cliente']);
        $this->assertStringNotContainsString('85.85.85.85', json_encode($payload));
    }
}
