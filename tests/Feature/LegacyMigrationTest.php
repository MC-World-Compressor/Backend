<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_production_table_is_upgraded_in_place(): void
    {
        // Tabla tal y como la dejaba la versión anterior.
        Schema::drop('servidores');
        Schema::create('servidores', function ($table): void {
            $table->id();
            $table->string('ruta')->nullable();
            $table->string('estado')->default('pendiente');
            $table->decimal('tamano_inicio', 8, 2)->nullable();
            $table->decimal('tamano_final', 8, 2)->nullable();
            $table->timestamp('fecha_expiracion')->nullable();
            $table->timestamp('fecha_creacion')->useCurrent();
            $table->string('ip')->nullable();
        });

        DB::table('servidores')->insert([
            'ruta' => 'mundos_pendientes/mundo_viejo.zip',
            'estado' => 'procesando',
            'tamano_inicio' => 123.45,
            'ip' => '1.2.3.4',
        ]);

        $migration = require database_path('migrations/2026_12_26_000001_create_or_upgrade_servidores_table.php');
        $migration->up();

        $row = DB::table('servidores')->first();
        $this->assertSame('procesando', $row->estado);
        $this->assertSame('mundos_pendientes/mundo_viejo.zip', $row->ruta_original);
        $this->assertSame(0, (int) $row->intentos);
        $this->assertNull($row->heartbeat_at);
        $this->assertTrue(Schema::hasColumn('servidores', 'upload_id'));
    }
}
