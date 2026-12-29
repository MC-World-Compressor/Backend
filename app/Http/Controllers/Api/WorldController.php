<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\ChunkedUploadService;
use App\Services\ClientInfo;
use App\Services\WorldUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * API pública, con las mismas rutas y respuestas que espera el frontend.
 */
class WorldController extends Controller
{
    public function queue(): JsonResponse
    {
        return response()->json([
            'cola' => Server::query()->queued()->count(),
        ]);
    }

    public function upload(
        Request $request,
        ChunkedUploadService $chunkedUploads,
        WorldUploadService $uploads,
        ClientInfo $clientInfo,
    ): JsonResponse {
        try {
            if ($this->isChunkedUpload($request)) {
                return $this->uploadChunk($request, $chunkedUploads, $uploads, $clientInfo);
            }

            $uploadedFile = $request->file('mundo_comprimido');

            if (! $uploadedFile) {
                return response()->json([
                    'error' => 'No se ha subido ningún archivo "mundo_comprimido".',
                ], 400);
            }

            if (! $uploadedFile->isValid()) {
                return response()->json([
                    'error' => 'Error en la subida del archivo: código '.$uploadedFile->getError(),
                ], 400);
            }

            $server = $uploads->createFromPath(
                $uploadedFile->getRealPath(),
                $uploadedFile->getClientOriginalName(),
                $clientInfo->fromRequest($request),
            );

            return $this->uploadResponse($server);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        } catch (Throwable $e) {
            Log::error('Error en la subida de un mundo.', ['error' => $e->getMessage()]);

            return response()->json([
                'error' => 'Error en el procesamiento del archivo: '.$e->getMessage(),
            ], 500);
        }
    }

    public function status(int|string $id): JsonResponse
    {
        $server = Server::findByPublicId($id);

        if ($server === null) {
            return response()->json(['error' => 'Servidor no encontrado'], 404);
        }

        $responseData = ['estado' => $server->estado];

        if ($server->estado === Server::STATUS_READY) {
            $responseData['download_url'] = $server->ruta
                ? Storage::disk('public')->url($server->ruta)
                : null;
            $responseData['fecha_expiracion'] = $server->fecha_expiracion;
            $responseData['fecha_creacion'] = $server->fecha_creacion;
            $responseData['tamano_inicio'] = $server->tamano_inicio;
            $responseData['tamano_final'] = $server->tamano_final;
        } elseif ($server->estado === Server::STATUS_PENDING) {
            $total = Server::query()->pending()->count();
            $position = Server::query()
                ->pending()
                ->where(function ($query) use ($server): void {
                    $query->where('fecha_creacion', '<', $server->fecha_creacion)
                        ->orWhere(function ($query) use ($server): void {
                            $query->where('fecha_creacion', $server->fecha_creacion)
                                ->where('id', '<=', $server->id);
                        });
                })
                ->count();

            $responseData['cola'] = "{$position}/{$total}";
        } elseif (in_array($server->estado, [Server::STATUS_PROCESSING, Server::STATUS_EXPIRED], true)) {
            $responseData['fecha_expiracion'] = $server->fecha_expiracion;
            $responseData['fecha_creacion'] = $server->fecha_creacion;
            $responseData['tamano_inicio'] = $server->tamano_inicio;
            $responseData['tamano_final'] = $server->tamano_final;
        } else {
            $responseData['error'] = $this->safeErrorMessage($server->error);
        }

        return response()->json($responseData);
    }

    /**
     * Motivo del error apto para el usuario: solo mensajes conocidos y sin
     * rutas internas; el resto queda genérico como hasta ahora.
     */
    private function safeErrorMessage(?string $error): string
    {
        $known = [
            'No se pudo encontrar el directorio del mundo (con level.dat).',
            'No se pudo abrir el archivo ZIP.',
            'No se pudo abrir el archivo TAR.',
            'Tipo de archivo no soportado.',
            'El archivo contiene demasiados ficheros.',
            'El mundo descomprimido supera el tamaño máximo permitido.',
            'El mundo descomprimido supera los límites permitidos.',
        ];

        return in_array($error, $known, true)
            ? $error
            : 'El servidor no ha podido procesarse o esta en un estado desconocido.';
    }

    private function isChunkedUpload(Request $request): bool
    {
        return $request->filled('uploadId')
            && $request->filled('fileName')
            && $request->input('totalChunks') !== null
            && $request->input('chunkIndex') !== null;
    }

    private function uploadChunk(
        Request $request,
        ChunkedUploadService $chunkedUploads,
        WorldUploadService $uploads,
        ClientInfo $clientInfo,
    ): JsonResponse {
        $uploadId = (string) $request->input('uploadId');

        // Reintento del último chunk cuando el mundo ya se creó.
        if ($existing = Server::query()->where('upload_id', $uploadId)->first()) {
            return $this->uploadResponse($existing);
        }

        $chunk = $request->file('mundo_comprimido');
        if (! $chunk) {
            return response()->json(['error' => 'No chunk file uploaded.'], 400);
        }

        $chunkIndex = filter_var($request->input('chunkIndex'), FILTER_VALIDATE_INT);
        $totalChunks = filter_var($request->input('totalChunks'), FILTER_VALIDATE_INT);
        if ($chunkIndex === false || $totalChunks === false) {
            return response()->json(['error' => 'chunkIndex/totalChunks no válidos.'], 400);
        }

        $result = $chunkedUploads->storeChunk(
            $uploadId,
            (string) $request->input('fileName'),
            $chunkIndex,
            $totalChunks,
            $request->input('isLastChunk') === 'true' || $request->input('isLastChunk') === true,
            $chunk,
        );

        if (! $result['complete']) {
            return response()->json([
                'status' => 'ok',
                'message' => "Chunk {$chunkIndex} recibido",
            ]);
        }

        $server = $uploads->createFromPath(
            $result['path'],
            $result['file_name'],
            $clientInfo->fromRequest($request),
            $uploadId,
            moveSource: true,
        );

        $chunkedUploads->discard($uploadId);

        return $this->uploadResponse($server);
    }

    private function uploadResponse(Server $server): JsonResponse
    {
        return response()->json([
            'message' => 'Archivo subido y procesado.',
            'servidor_id' => $server->publicId(),
            'estado' => $server->estado,
        ], 201);
    }
}
