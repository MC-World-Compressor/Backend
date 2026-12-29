<?php

namespace Tests\Feature;

use App\Jobs\ProcessWorldJob;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class WorldApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Notification::fake();
    }

    public function test_test_and_queue_endpoints_keep_their_shape(): void
    {
        Server::factory()->create(['estado' => Server::STATUS_PENDING]);
        Server::factory()->create(['estado' => Server::STATUS_PROCESSING]);
        Server::factory()->create(['estado' => Server::STATUS_READY]);

        $this->getJson('/api/test')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/api/cola')->assertOk()->assertExactJson(['cola' => 2]);
    }

    public function test_direct_upload_creates_pending_server_and_dispatches_job(): void
    {
        $response = $this->post('/api/subir', [
            'mundo_comprimido' => new UploadedFile($this->makeWorldZip(), 'Mi Mundo.zip', 'application/zip', null, true),
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Archivo subido y procesado.')
            ->assertJsonPath('estado', 'pendiente');

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $response->json('servidor_id'));
        $server = Server::query()->where('uuid', $response->json('servidor_id'))->firstOrFail();
        Storage::disk('local')->assertExists($server->ruta_original);
        Queue::assertPushed(ProcessWorldJob::class, fn (ProcessWorldJob $job): bool => $job->serverId === $server->id);
    }

    public function test_upload_without_file_and_with_bad_extension(): void
    {
        $this->postJson('/api/subir')
            ->assertStatus(400)
            ->assertJsonPath('error', 'No se ha subido ningún archivo "mundo_comprimido".');

        $path = tempnam(sys_get_temp_dir(), 'world');
        file_put_contents($path, 'no soy un zip');

        $this->post('/api/subir', [
            'mundo_comprimido' => new UploadedFile($path, 'mundo.rar', null, null, true),
        ])->assertStatus(400)->assertJsonPath('error', 'Solo se admiten archivos .zip, .tar o .tar.gz.');
    }

    public function test_chunked_upload_assembles_and_is_idempotent(): void
    {
        $contents = file_get_contents($this->makeWorldZip());
        $half = intdiv(strlen($contents), 2);
        $chunks = [substr($contents, 0, $half), substr($contents, $half)];

        foreach ($chunks as $index => $chunkContents) {
            $chunkPath = tempnam(sys_get_temp_dir(), 'chunk');
            file_put_contents($chunkPath, $chunkContents);

            $response = $this->post('/api/subir', [
                'mundo_comprimido' => new UploadedFile($chunkPath, 'chunk', null, null, true),
                'uploadId' => '1234567890123',
                'fileName' => 'mundo.zip',
                'chunkIndex' => $index,
                'totalChunks' => 2,
                'isLastChunk' => $index === 1 ? 'true' : 'false',
            ]);

            if ($index === 0) {
                $response->assertOk()->assertExactJson([
                    'status' => 'ok',
                    'message' => 'Chunk 0 recibido',
                ]);
            } else {
                $response->assertCreated()->assertJsonPath('estado', 'pendiente');
                $serverId = $response->json('servidor_id');
            }
        }

        // Reintentar el último chunk no duplica el mundo.
        $chunkPath = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents($chunkPath, $chunks[1]);

        $this->post('/api/subir', [
            'mundo_comprimido' => new UploadedFile($chunkPath, 'chunk', null, null, true),
            'uploadId' => '1234567890123',
            'fileName' => 'mundo.zip',
            'chunkIndex' => 1,
            'totalChunks' => 2,
            'isLastChunk' => 'true',
        ])->assertCreated()->assertJsonPath('servidor_id', $serverId);

        $this->assertSame(1, Server::query()->count());
    }

    public function test_missing_chunk_keeps_uploaded_chunks_and_rejects_traversal(): void
    {
        $chunkPath = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents($chunkPath, 'segunda mitad');

        $this->post('/api/subir', [
            'mundo_comprimido' => new UploadedFile($chunkPath, 'chunk', null, null, true),
            'uploadId' => 'upload-1',
            'fileName' => 'mundo.zip',
            'chunkIndex' => 1,
            'totalChunks' => 2,
            'isLastChunk' => 'true',
        ])->assertStatus(400)->assertJsonPath('error', 'Falta el chunk 0');

        $chunkPath = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents($chunkPath, 'x');

        $this->post('/api/subir', [
            'mundo_comprimido' => new UploadedFile($chunkPath, 'chunk', null, null, true),
            'uploadId' => '../../fuera',
            'fileName' => 'mundo.zip',
            'chunkIndex' => 0,
            'totalChunks' => 1,
            'isLastChunk' => 'true',
        ])->assertStatus(400);
    }

    public function test_status_shapes_for_each_state(): void
    {
        $first = Server::factory()->create(['estado' => Server::STATUS_PENDING]);
        $second = Server::factory()->create(['estado' => Server::STATUS_PENDING]);

        $this->getJson('/api/estado/'.$second->uuid)
            ->assertOk()
            ->assertExactJson(['estado' => 'pendiente', 'cola' => '2/2']);

        $ready = Server::factory()->create([
            'estado' => Server::STATUS_READY,
            'ruta' => 'mundos_procesados/mundo_abc_compressed.zip',
            'tamano_inicio' => 10.5,
            'tamano_final' => 4.25,
        ]);

        $this->getJson('/api/estado/'.$ready->uuid)
            ->assertOk()
            ->assertJsonPath('estado', 'listo')
            ->assertJsonPath('tamano_inicio', 10.5)
            ->assertJsonPath('tamano_final', 4.25)
            ->assertJsonStructure(['download_url', 'fecha_expiracion', 'fecha_creacion']);

        $error = Server::factory()->create(['estado' => Server::STATUS_ERROR]);
        $this->getJson('/api/estado/'.$error->uuid)
            ->assertOk()
            ->assertJsonPath('estado', 'error_procesamiento')
            ->assertJsonStructure(['error']);

        // El número solo vale para mundos anteriores al cambio a UUID.
        $this->getJson('/api/estado/'.$second->id)->assertNotFound();
        $legacy = Server::factory()->create(['legacy_id_access' => true]);
        $this->getJson('/api/estado/'.$legacy->id)->assertOk();

        $this->getJson('/api/estado/999999')
            ->assertNotFound()
            ->assertExactJson(['error' => 'Servidor no encontrado']);
    }

    public function test_chunks_can_arrive_out_of_order(): void
    {
        $contents = file_get_contents($this->makeWorldZip());
        $third = intdiv(strlen($contents), 3);
        $chunks = [
            substr($contents, 0, $third),
            substr($contents, $third, $third),
            substr($contents, $third * 2),
        ];

        // Orden 2, 0, 1 sin marcar ninguno como último (subida en paralelo):
        // completa el que cierra el conjunto.
        foreach ([2, 0, 1] as $position => $index) {
            $chunkPath = tempnam(sys_get_temp_dir(), 'chunk');
            file_put_contents($chunkPath, $chunks[$index]);

            $response = $this->post('/api/subir', [
                'mundo_comprimido' => new UploadedFile($chunkPath, 'chunk', null, null, true),
                'uploadId' => 'parallel-1',
                'fileName' => 'mundo.zip',
                'chunkIndex' => $index,
                'totalChunks' => 3,
                'isLastChunk' => 'false',
            ]);

            if ($position < 2) {
                $response->assertOk();
            } else {
                $response->assertCreated()->assertJsonPath('estado', 'pendiente');
            }
        }

        $this->assertSame(1, Server::query()->count());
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
