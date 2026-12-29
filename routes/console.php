<?php

use App\Console\Commands\CleanupExpiredWorlds;
use App\Console\Commands\RecoverStuckWorlds;
use Illuminate\Support\Facades\Schedule;

// Rescate de mundos atascados: cada minuto, para que una caída de la
// máquina o del worker se recupere sola al volver.
Schedule::command(RecoverStuckWorlds::class)
    ->everyMinute()
    ->withoutOverlapping();

// Expiración de resultados y limpieza de temporales.
Schedule::command(CleanupExpiredWorlds::class)
    ->hourly()
    ->withoutOverlapping();
