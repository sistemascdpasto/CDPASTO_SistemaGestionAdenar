<?php

namespace App\Http\Controllers\Seguridad;

use App\Http\Controllers\Controller;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Services\Seguridad\EvaluacionOwdCumplimientoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class EvaluacionOwdCumplimientoController extends Controller
{
    public function show(Colaborador $colaborador, EvaluacionOwdCumplimientoService $service): Response
    {
        $resultado = $service->calcular($colaborador);
        $resultado['preguntas_incumplidas'] = $resultado['preguntas_incumplidas']->load('evaluacionOwd:id,fecha_evaluacion,pillar');

        return Inertia::render('seguridad/evaluaciones-owd/cumplimiento-colaborador', [
            'colaborador' => $colaborador->only(['id', 'nombres', 'apellidos', 'cedula', 'codigo_qr_skap']),
            'cumplimiento' => $resultado,
        ]);
    }

    public function historial(
        Colaborador $colaborador,
        Request $request,
        EvaluacionOwdCumplimientoService $service,
    ): Response|JsonResponse
    {
        if ($request->wantsJson()) {
            $mes = $request->integer('mes');
            $anio = $request->integer('anio');

            if ($mes < 1 || $mes > 12) {
                $mes = (int) now()->month;
            }

            if ($anio < 2000 || $anio > 2100) {
                $anio = (int) now()->year;
            }

            $hasta = Carbon::create($anio, $mes, 1)->endOfMonth();
            $desde = $hasta->copy()->subMonths(3)->startOfDay();
            $historial = EvaluacionOwdPregunta::query()
                ->with('evaluacionOwd:id,fecha_evaluacion,pillar,agencia')
                ->whereHas('evaluacionOwd', function ($query) use ($colaborador, $desde, $hasta) {
                    $query->where('colaborador_id', $colaborador->id)
                        ->whereBetween('fecha_evaluacion', [$desde, $hasta]);
                })
                ->orderByDesc(EvaluacionOwd::select('fecha_evaluacion')
                    ->whereColumn('id', 'evaluacion_owd_preguntas.evaluacion_owd_id'))
                ->orderByDesc('id')
                ->paginate(10)
                ->withQueryString();

            return response()->json(['historial' => $historial]);
        }

        return Inertia::render('seguridad/evaluaciones-owd/cumplimiento-colaborador', [
            'colaborador' => $colaborador->only(['id', 'nombres', 'apellidos', 'cedula', 'codigo_qr_skap']),
            'cumplimiento' => $service->calcular($colaborador),
            'evolucion' => $service->evolucion($colaborador),
        ]);
    }
}
