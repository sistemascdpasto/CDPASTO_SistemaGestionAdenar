<?php

namespace App\Http\Controllers\Seguridad;

use App\Http\Controllers\Controller;
use App\Http\Requests\Seguridad\ImportarEvaluacionesOwdRequest;
use App\Services\Seguridad\EvaluacionOwdImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;

class EvaluacionOwdImportController extends Controller
{
    public function store(ImportarEvaluacionesOwdRequest $request, EvaluacionOwdImportService $service): RedirectResponse
    {
        $rutas = collect($request->file('archivos'))
            ->mapWithKeys(fn ($archivo) => [$archivo->getRealPath() => $archivo->getClientOriginalName()])
            ->all();

        $datos = $request->validated();
        $mes = (int) $datos['mes'];
        $anio = (int) $datos['anio'];
        $resultado = $service->importar($rutas, $mes, $anio, $request->user());

        $mensaje = "Importación OWD de {$mes}/{$anio} completa ({$resultado['archivos_procesados']} archivo(s), {$resultado['evaluaciones_identificadas']} evaluaciones): "
            ."{$resultado['nuevos']} preguntas nuevas, "
            ."{$resultado['duplicados']} duplicadas, "
            ."{$resultado['sin_coincidencia_qr']} sin coincidencia de QR, "
            ."{$resultado['omitidos_fuera_periodo']} fuera del período (no importadas), "
            ."{$resultado['errores']} con error.";

        $tipo = match (true) {
            $resultado['archivos_procesados'] === 0 => 'error',
            $resultado['sin_coincidencia_qr'] > 0 || $resultado['omitidos_fuera_periodo'] > 0 || $resultado['errores'] > 0 => 'warning',
            default => 'success',
        };

        $periodo = Carbon::create($anio, $mes, 1);

        return to_route('seguridad.evaluaciones-owd.index', [
            'fecha_desde' => $periodo->copy()->startOfMonth()->toDateString(),
            'fecha_hasta' => $periodo->copy()->endOfMonth()->toDateString(),
        ])
            ->with('status', ['message' => $mensaje, 'type' => $tipo]);
    }
}
