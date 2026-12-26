<?php

namespace App\Console\Commands;

use App\Models\Server;
use Illuminate\Console\Command;

/**
 * Proceso auxiliar que actualiza el heartbeat mientras un mundo se procesa.
 *
 * Se lanza como proceso separado (no fork) porque un hijo fork() del worker
 * interfería con los sockets de Taskmaster/Thanos y el snap() se colgaba.
 */
class WorldHeartbeat extends Command
{
    protected $signature = 'worlds:heartbeat {serverId} {token} {parentPid}';

    protected $description = 'Actualiza el heartbeat de un mundo en procesado.';

    protected $hidden = true;

    public function handle(): int
    {
        $serverId = (int) $this->argument('serverId');
        $token = (string) $this->argument('token');
        $parentPid = (int) $this->argument('parentPid');
        $interval = max(5, (int) config('worlds.heartbeat_interval'));

        while (posix_kill($parentPid, 0)) {
            for ($elapsed = 0; $elapsed < $interval; $elapsed++) {
                if (! posix_kill($parentPid, 0)) {
                    return self::SUCCESS;
                }
                sleep(1);
            }

            $updated = Server::query()
                ->whereKey($serverId)
                ->where('estado', Server::STATUS_PROCESSING)
                ->where('processing_token', $token)
                ->update(['heartbeat_at' => now()]);

            if ($updated === 0) {
                return self::SUCCESS;
            }
        }

        return self::SUCCESS;
    }
}
