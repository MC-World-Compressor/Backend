<?php

namespace Database\Factories;

use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    protected $model = Server::class;

    public function definition(): array
    {
        return [
            'ruta' => 'mundos_pendientes/world_test.zip',
            'ruta_original' => 'mundos_pendientes/world_test.zip',
            'nombre_original' => 'world.zip',
            'estado' => Server::STATUS_PENDING,
            'fecha_expiracion' => now()->addDay(),
            'tamano_inicio' => 1.5,
            'tamano_final' => null,
            'ip' => '127.0.0.1',
            'intentos' => 0,
        ];
    }
}
