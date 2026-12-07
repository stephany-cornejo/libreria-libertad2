<?php

namespace App\Http\Controllers\Api;

use App\Console\Commands\CrearRespaldo;
use App\Http\Controllers\Controller;
use App\Services\AlmacenRespaldos;
use App\Services\RespaldoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Respaldo diario invocado por Vercel Cron (GET con "Authorization: Bearer CRON_SECRET").
 * En Vercel no hay un proceso permanente para schedule:run, así que el cron llama a esta ruta.
 */
class RespaldoProgramadoController extends Controller
{
    public function __invoke(Request $request, RespaldoService $respaldos, AlmacenRespaldos $almacen): JsonResponse
    {
        $secreto = (string) config('respaldo.cron_secret');
        if (strlen($secreto) < 16 || !hash_equals('Bearer '.$secreto, (string) $request->header('Authorization'))) {
            return response()->json(['mensaje' => 'No autorizado.'], 401);
        }

        if (!$almacen->externo()) {
            return response()->json(['mensaje' => 'Configura RESPALDO_DISCO: el disco del servidor no conserva los respaldos.'], 503);
        }

        $ruta = CrearRespaldo::rutaNueva('respaldo');
        try {
            $resultado = $respaldos->crear(DB::connection(), $ruta);
            $copia = $almacen->publicar($ruta);
            $eliminados = $almacen->rotar((int) config('respaldo.conservar'));
        } finally {
            if (is_file($ruta)) {
                unlink($ruta);
            }
        }

        return response()->json([
            'respaldo' => $copia,
            'filas' => array_map(fn ($tabla) => $tabla['filas'], $resultado['tablas']),
            'eliminados' => $eliminados,
        ]);
    }
}
