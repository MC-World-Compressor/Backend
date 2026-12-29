<?php

use App\Http\Controllers\Api\WorldController;
use Illuminate\Support\Facades\Route;

// Rutas históricas que usa el frontend oficial. No cambiar sin tocar el front.
Route::get('/test', fn () => response()->json(['status' => 'ok']));
Route::get('/cola', [WorldController::class, 'queue']);
Route::post('/subir', [WorldController::class, 'upload']);
Route::get('/estado/{id}', [WorldController::class, 'status']);
