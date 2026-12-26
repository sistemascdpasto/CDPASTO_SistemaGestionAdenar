<?php

namespace App\Http\Controllers\Colaborador;

use App\Http\Controllers\Controller;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EvaluacionOwdPortalController extends Controller
{
    public function index(Request $request): Response
    {
        $colaborador = $request->user()->colaborador ?? abort(
            403,
            'Tu cuenta todavía no está vinculada a un registro de colaborador. Contacta a un administrador.'
        );

        $preguntas = EvaluacionOwdPregunta::query()
            ->select(['id', 'evaluacion_owd_id', 'proceso', 'actividad', 'tarea', 'puntuacion', 'requiere_plan_accion'])
            ->with([
                'evaluacionOwd:id,colaborador_id,fecha_evaluacion,qr_safety',
                'planAccion:id,evaluacion_owd_pregunta_id,estado,fecha_vencimiento,observaciones',
            ])
            ->whereHas('evaluacionOwd', fn ($query) => $query->where('colaborador_id', $colaborador->id))
            ->orderByDesc(
                EvaluacionOwd::select('fecha_evaluacion')
                    ->whereColumn('id', 'evaluacion_owd_preguntas.evaluacion_owd_id')
            )
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (EvaluacionOwdPregunta $pregunta) => [
                'id' => $pregunta->id,
                'fecha' => $pregunta->evaluacionOwd->fecha_evaluacion?->format('Y-m-d'),
                'qr' => $pregunta->evaluacionOwd->qr_safety,
                'proceso' => $pregunta->proceso,
                'actividad' => $pregunta->actividad,
                'tarea' => $pregunta->tarea,
                'puntuacion' => $pregunta->puntuacion,
                'requiere_plan_accion' => $pregunta->requiere_plan_accion,
                'plan_accion' => $pregunta->planAccion ? [
                    'estado' => $pregunta->planAccion->estado,
                    'fecha_vencimiento' => $pregunta->planAccion->fecha_vencimiento?->format('Y-m-d'),
                    'observaciones' => $pregunta->planAccion->observaciones,
                ] : null,
            ]);

        return Inertia::render('colaborador/mis-evaluaciones-owd/index', [
            'colaborador' => $colaborador->only(['id', 'nombres', 'apellidos', 'cedula']),
            'preguntas' => $preguntas,
        ]);
    }
}
