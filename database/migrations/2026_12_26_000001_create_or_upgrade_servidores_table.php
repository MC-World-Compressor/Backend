<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla en instalaciones nuevas y la actualiza en sitio si viene
     * de la versión anterior, conservando los datos de producción.
     */
    public function up(): void
    {
        if (! Schema::hasTable('servidores')) {
            Schema::create('servidores', function (Blueprint $table): void {
                $table->id();
                $table->string('ruta')->nullable();
                $table->string('ruta_original')->nullable();
                $table->string('nombre_original')->nullable();
                $table->string('estado')->default('pendiente')->index();
                $table->decimal('tamano_inicio', 12, 2)->nullable();
                $table->decimal('tamano_final', 12, 2)->nullable();
                $table->timestamp('fecha_expiracion')->nullable();
                $table->timestamp('fecha_creacion')->useCurrent();
                $table->timestamp('fecha_actualizacion')->nullable();
                $table->string('ip')->nullable();
                $table->string('upload_id')->nullable()->unique();
                $table->unsignedInteger('intentos')->default(0);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('heartbeat_at')->nullable()->index();
                $table->timestamp('finished_at')->nullable();
                $table->string('processing_token')->nullable();
                $table->text('error')->nullable();
            });

            return;
        }

        Schema::table('servidores', function (Blueprint $table): void {
            if (! Schema::hasColumn('servidores', 'ruta_original')) {
                $table->string('ruta_original')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'nombre_original')) {
                $table->string('nombre_original')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'fecha_actualizacion')) {
                $table->timestamp('fecha_actualizacion')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'upload_id')) {
                $table->string('upload_id')->nullable()->unique();
            }
            if (! Schema::hasColumn('servidores', 'intentos')) {
                $table->unsignedInteger('intentos')->default(0);
            }
            if (! Schema::hasColumn('servidores', 'started_at')) {
                $table->timestamp('started_at')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'heartbeat_at')) {
                $table->timestamp('heartbeat_at')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'finished_at')) {
                $table->timestamp('finished_at')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'processing_token')) {
                $table->string('processing_token')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'error')) {
                $table->text('error')->nullable();
            }
            if (! Schema::hasIndex('servidores', ['estado'])) {
                $table->index('estado');
            }
            if (! Schema::hasIndex('servidores', ['heartbeat_at'])) {
                $table->index('heartbeat_at');
            }
        });

        // En la versión anterior el original pendiente vivía en `ruta`, en el
        // disco público. Se anota como original para poder recuperarlo; el
        // procesador sabe leerlo de ahí si aún no está en el disco privado.
        DB::table('servidores')
            ->whereNull('ruta_original')
            ->whereNotNull('ruta')
            ->whereIn('estado', ['pendiente', 'procesando'])
            ->update(['ruta_original' => DB::raw('ruta')]);

        // Un mundo que quedó en "procesando" con el código viejo no tiene
        // heartbeat: al arrancar el nuevo, la recuperación lo devolverá a la
        // cola en vez de dejarlo colgado para siempre.
    }

    public function down(): void
    {
        // No se borra la tabla: puede contener datos de producción anteriores
        // a esta migración. Solo se retiran las columnas nuevas si existen.
        if (! Schema::hasTable('servidores')) {
            return;
        }

        $columns = array_values(array_filter(
            ['ruta_original', 'nombre_original', 'fecha_actualizacion', 'intentos', 'started_at', 'heartbeat_at', 'finished_at', 'processing_token', 'error', 'upload_id'],
            fn (string $column): bool => Schema::hasColumn('servidores', $column),
        ));

        if ($columns !== []) {
            Schema::table('servidores', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
