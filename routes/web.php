<?php

use Illuminate\Support\Facades\Route;

// El backend es solo API; el frontend vive en su propio proyecto.
Route::get('/', fn () => response()->json([
    'status' => 'ok',
    'service' => config('app.name'),
]));
