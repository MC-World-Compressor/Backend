<?php

namespace Tests\Feature;

use App\Jobs\ProcessWorldJob;
use App\Models\Server;
use App\Services\WorldProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class WorldProcessingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
    }

    public function test_job_processes_world_and_deletes_original(): void
    {
        Storage::disk('local')->put('mundos_pendientes/mundo_abc.zip', file_get_contents($this->makeWorldZip()));

        $server = Server::factory()->create([
            'ruta' => 'mundos_pendientes/mundo_abc.zip',
            'ruta_original' => 'mundos_pendientes/mundo_abc.zip',
            'nombre_original' => 'mundo.zip',
        ]);

        (new ProcessWorldJob($server->id))->handle(app(WorldProcessor::class));

        $server->refresh();
        $this->assertSame(Server::STATUS_READY, $server->estado);
        $this->assertSame(1, $server->intentos);
        $this->assertNotNull($server->tamano_final);
        Storage::disk('public')->assertExists($server->ruta);
        Storage::disk('local')->assertMissing('mundos_pendientes/mundo_abc.zip');

        $zip = new ZipArchive;
        $zip->open(Storage::disk('public')->path($server->ruta));
        $this->assertNotFalse($zip->locateName('mundo/level.dat'));
        $zip->close();
    }

    public function test_invalid_archive_fails_definitively_without_retries_and_deletes_original(): void
    {
        Storage::disk('local')->put('mundos_pendientes/roto_abc.zip', 'esto no es un zip');

        $server = Server::factory()->create([
            'ruta' => 'mundos_pendientes/roto_abc.zip',
            'ruta_original' => 'mundos_pendientes/roto_abc.zip',
            'nombre_original' => 'roto.zip',
        ]);

        (new ProcessWorldJob($server->id))->handle(app(WorldProcessor::class));

        $server->refresh();
        $this->assertSame(Server::STATUS_ERROR, $server->estado);
        $this->assertSame(1, $server->intentos);
        $this->assertNotNull($server->error);
        Storage::disk('local')->assertMissing('mundos_pendientes/roto_abc.zip');
        $this->assertNull($server->ruta_original);
    }

    public function test_duplicate_job_does_not_claim_a_world_with_fresh_heartbeat(): void
    {
        $server = Server::factory()->create([
            'estado' => Server::STATUS_PROCESSING,
            'intentos' => 1,
            'heartbeat_at' => now(),
            'processing_token' => 'token-vivo',
        ]);

        (new ProcessWorldJob($server->id))->handle(app(WorldProcessor::class));

        $server->refresh();
        $this->assertSame(Server::STATUS_PROCESSING, $server->estado);
        $this->assertSame(1, $server->intentos);
        $this->assertSame('token-vivo', $server->processing_token);
    }

    public function test_stuck_processing_world_is_recovered(): void
    {
        Queue::fake();

        $stuck = Server::factory()->create([
            'estado' => Server::STATUS_PROCESSING,
            'intentos' => 1,
            'started_at' => now()->subHour(),
            'heartbeat_at' => now()->subHour(),
            'processing_token' => 'token-viejo',
        ]);

        $exhausted = Server::factory()->create([
            'estado' => Server::STATUS_PROCESSING,
            'intentos' => 3,
            'heartbeat_at' => now()->subHour(),
        ]);

        $alive = Server::factory()->create([
            'estado' => Server::STATUS_PROCESSING,
            'intentos' => 1,
            'heartbeat_at' => now(),
        ]);

        $this->artisan('worlds:recover-stuck')->assertSuccessful();

        $this->assertSame(Server::STATUS_PENDING, $stuck->refresh()->estado);
        $this->assertSame(Server::STATUS_ERROR, $exhausted->refresh()->estado);
        $this->assertSame(Server::STATUS_PROCESSING, $alive->refresh()->estado);
        Queue::assertPushed(ProcessWorldJob::class, fn (ProcessWorldJob $job): bool => $job->serverId === $stuck->id);
    }

    public function test_cleanup_only_expires_ready_worlds(): void
    {
        Storage::disk('public')->put('mundos_procesados/mundo_abc_compressed.zip', 'zip');

        $ready = Server::factory()->create([
            'estado' => Server::STATUS_READY,
            'ruta' => 'mundos_procesados/mundo_abc_compressed.zip',
            'fecha_expiracion' => now()->subMinute(),
        ]);

        $pending = Server::factory()->create([
            'estado' => Server::STATUS_PENDING,
            'fecha_expiracion' => now()->subDays(2),
        ]);

        $processing = Server::factory()->create([
            'estado' => Server::STATUS_PROCESSING,
            'fecha_expiracion' => now()->subDays(2),
            'heartbeat_at' => now(),
        ]);

        $this->artisan('servers:cleanup-expired')->assertSuccessful();

        $this->assertSame(Server::STATUS_EXPIRED, $ready->refresh()->estado);
        $this->assertNull($ready->ruta);
        Storage::disk('public')->assertMissing('mundos_procesados/mundo_abc_compressed.zip');
        $this->assertSame(Server::STATUS_PENDING, $pending->refresh()->estado);
        $this->assertSame(Server::STATUS_PROCESSING, $processing->refresh()->estado);
    }

    public function test_zip_slip_entries_are_ignored(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'world').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mundo/level.dat', 'fake-level-data');
        $zip->addFromString('../fuera.txt', 'no debería salir');
        $zip->close();

        Storage::disk('local')->put('mundos_pendientes/mundo_abc.zip', file_get_contents($path));

        $server = Server::factory()->create([
            'ruta' => 'mundos_pendientes/mundo_abc.zip',
            'ruta_original' => 'mundos_pendientes/mundo_abc.zip',
            'nombre_original' => 'mundo.zip',
        ]);

        (new ProcessWorldJob($server->id))->handle(app(WorldProcessor::class));

        $this->assertSame(Server::STATUS_READY, $server->refresh()->estado);
        $this->assertFileDoesNotExist(storage_path('app/private/fuera.txt'));
        $this->assertFileDoesNotExist(storage_path('app/fuera.txt'));
    }

    private function makeWorldZip(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'world').'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mundo/level.dat', 'fake-level-data');
        $zip->addFromString('mundo/playerdata/player.dat', 'fake-player-data');
        $zip->close();

        return $path;
    }
}
