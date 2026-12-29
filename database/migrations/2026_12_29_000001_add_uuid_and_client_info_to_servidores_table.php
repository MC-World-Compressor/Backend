<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * UUID público en vez del id numérico predecible y datos del cliente
     * que subió el mundo. El historial se conserva: a los mundos que ya
     * existían se les genera su UUID y se les permite seguir entrando por
     * el enlace antiguo con número (legacy_id_access).
     */
    public function up(): void
    {
        Schema::table('servidores', function (Blueprint $table): void {
            if (! Schema::hasColumn('servidores', 'uuid')) {
                $table->uuid('uuid')->nullable()->unique();
            }
            if (! Schema::hasColumn('servidores', 'legacy_id_access')) {
                $table->boolean('legacy_id_access')->default(false);
            }
            if (! Schema::hasColumn('servidores', 'user_agent')) {
                $table->text('user_agent')->nullable();
            }
            if (! Schema::hasColumn('servidores', 'device_type')) {
                $table->string('device_type', 32)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'os')) {
                $table->string('os', 64)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'browser')) {
                $table->string('browser', 64)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'browser_version')) {
                $table->string('browser_version', 32)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'country_code')) {
                $table->string('country_code', 2)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'country_name')) {
                $table->string('country_name', 128)->nullable();
            }
            if (! Schema::hasColumn('servidores', 'accept_language')) {
                $table->string('accept_language', 255)->nullable();
            }
        });

        DB::table('servidores')
            ->whereNull('uuid')
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('servidores')->where('id', $row->id)->update([
                        'uuid' => (string) Str::uuid(),
                        'legacy_id_access' => true,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('servidores', function (Blueprint $table): void {
            $table->dropUnique(['uuid']);
            $table->dropColumn([
                'uuid',
                'legacy_id_access',
                'user_agent',
                'device_type',
                'os',
                'browser',
                'browser_version',
                'country_code',
                'country_name',
                'accept_language',
            ]);
        });
    }
};
