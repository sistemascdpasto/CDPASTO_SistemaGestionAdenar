<?php

namespace App\Http\Controllers\Seguridad;

use App\Http\Controllers\Controller;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Services\Seguridad\EvaluacionOwdIndicadoresService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class EvaluacionOwdController extends Controller
{
    public function index(Request $request, EvaluacionOwdIndicadoresService $indicadoresService): Response
    {
        $fechas = $request->validate([
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $fechaDesde = $fechas['fecha_desde'] ?? null;
        $fechaHasta = $fechas['fecha_hasta'] ?? null;

        if (blank($fechaDesde) && blank($fechaHasta)) {
            $mesActual = now();
            $fechaDesde = $mesActual->copy()->startOfMonth()->toDateString();
            $fechaHasta = $mesActual->copy()->endOfMonth()->toDateString();
        } elseif (blank($fechaDesde)) {
            $fechaDesde = Carbon::parse($fechaHasta)->startOfMonth()->toDateString();
        } elseif (blank($fechaHasta)) {
            $fechaHasta = Carbon::parse($fechaDesde)->endOfMonth()->toDateString();
        }

        $request->merge(['fecha_desde' => $fechaDesde, 'fecha_hasta' => $fechaHasta]);
        $request->validate([
            'fecha_desde' => ['required', 'date_format:Y-m-d'],
            'fecha_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_desde'],
        ]);

        $filtros = $request->only([
            'colaborador', 'evaluador', 'fecha_desde', 'fecha_hasta', 'bu', 'pais', 'region', 'uen',
            'agencia', 'type', 'pillar', 'puntuacion', 'plan_accion',
        ]);

        $filtrarPreguntas = static function ($query) use ($filtros): void {
            $query
                ->when($filtros['puntuacion'] ?? null, fn ($q, $v) => $q->where('puntuacion', $v))
                ->when(
                    isset($filtros['plan_accion']) && $filtros['plan_accion'] !== '',
                    fn ($q) => $q->where('requiere_plan_accion', filter_var($filtros['plan_accion'], FILTER_VALIDATE_BOOLEAN)),
                );
        };

        $base = EvaluacionOwd::query()
            ->whereDate('fecha_evaluacion', '>=', $filtros['fecha_desde'])
            ->whereDate('fecha_evaluacion', '<=', $filtros['fecha_hasta'])
            ->when($filtros['bu'] ?? null, fn ($q, $v) => $q->where('bu', $v))
            ->when($filtros['pais'] ?? null, fn ($q, $v) => $q->where('pais', $v))
            ->when($filtros['region'] ?? null, fn ($q, $v) => $q->where('region', $v))
            ->when($filtros['uen'] ?? null, fn ($q, $v) => $q->where('uen', $v))
            ->when($filtros['agencia'] ?? null, fn ($q, $v) => $q->where('agencia', $v))
            ->when($filtros['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($filtros['pillar'] ?? null, fn ($q, $v) => $q->where('pillar', $v))
            ->when($filtros['colaborador'] ?? null, function ($q, $v) {
                $q->where(fn ($qq) => $qq->where('evaluado', 'like', "%{$v}%")->orWhere('qr_safety', 'like', "%{$v}%"));
            })
            ->when($filtros['evaluador'] ?? null, function ($q, $v) {
                $q->where(fn ($qq) => $qq->where('evaluador', 'like', "%{$v}%")->orWhere('qr_safety_evaluador', 'like', "%{$v}%"));
            })
            ->whereHas('preguntas', $filtrarPreguntas);

        $evaluadorTipo = "CASE WHEN evaluador_colaborador_id IS NOT NULL THEN 'id' WHEN NULLIF(qr_safety_evaluador, '') IS NOT NULL THEN 'qr' ELSE 'nombre' END";
        $evaluadorValor = "CASE WHEN evaluador_colaborador_id IS NOT NULL THEN CAST(evaluador_colaborador_id AS CHAR) WHEN NULLIF(qr_safety_evaluador, '') IS NOT NULL THEN qr_safety_evaluador ELSE LOWER(TRIM(COALESCE(evaluador, ''))) END";
        $evaluadoTipo = "CASE WHEN colaborador_id IS NOT NULL THEN 'id' WHEN NULLIF(qr_safety, '') IS NOT NULL THEN 'qr' ELSE 'nombre' END";
        $evaluadoValor = "CASE WHEN colaborador_id IS NOT NULL THEN CAST(colaborador_id AS CHAR) WHEN NULLIF(qr_safety, '') IS NOT NULL THEN qr_safety ELSE LOWER(TRIM(COALESCE(evaluado, ''))) END";

        $grupos = (clone $base)
            ->selectRaw("{$evaluadorTipo} AS evaluador_tipo, {$evaluadorValor} AS evaluador_valor, {$evaluadoTipo} AS evaluado_tipo, {$evaluadoValor} AS evaluado_valor")
            ->selectRaw('COUNT(*) AS evaluaciones_count, MAX(fecha_evaluacion) AS ultima_fecha')
            ->groupByRaw("{$evaluadorTipo}, {$evaluadorValor}, {$evaluadoTipo}, {$evaluadoValor}")
            ->orderByDesc('ultima_fecha')
            ->paginate(20)
            ->withQueryString();

        $aplicarIdentidad = static function ($query, string $tipo, string $valor, string $id, string $qr, string $nombre): void {
            if ($tipo === 'id') {
                $query->whereNotNull($id)->where($id, (int) $valor);

                return;
            }

            $query->whereNull($id);

            if ($tipo === 'qr') {
                $query->whereNotNull($qr)->where($qr, '!=', '')->where($qr, $valor);

                return;
            }

            $query
                ->where(fn ($q) => $q->whereNull($qr)->orWhere($qr, ''))
                ->whereRaw("LOWER(TRIM(COALESCE({$nombre}, ''))) = ?", [$valor]);
        };

        $filasGrupo = collect($grupos->items());
        $evaluaciones = collect();

        if ($filasGrupo->isNotEmpty()) {
            $evaluaciones = (clone $base)
                ->where(function ($query) use ($filasGrupo, $aplicarIdentidad) {
                    foreach ($filasGrupo as $grupo) {
                        $query->orWhere(function ($par) use ($grupo, $aplicarIdentidad) {
                            $aplicarIdentidad($par, $grupo->evaluador_tipo, (string) $grupo->evaluador_valor, 'evaluador_colaborador_id', 'qr_safety_evaluador', 'evaluador');
                            $aplicarIdentidad($par, $grupo->evaluado_tipo, (string) $grupo->evaluado_valor, 'colaborador_id', 'qr_safety', 'evaluado');
                        });
                    }
                })
                ->with([
                    'colaborador:id,nombres,apellidos,cedula',
                    'evaluadorColaborador:id,nombres,apellidos',
                ])
                ->withCount(['preguntas as preguntas_filtradas_count' => $filtrarPreguntas])
                ->orderByDesc('fecha_evaluacion')
                ->get([
                    'id', 'evaluador_colaborador_id', 'evaluador', 'qr_safety_evaluador',
                    'colaborador_id', 'evaluado', 'qr_safety', 'fecha_evaluacion', 'pillar',
                ]);
        }

        $identidad = static function (?int $id, ?string $qr, ?string $nombre): array {
            if ($id !== null) {
                return ['id', (string) $id];
            }

            if ($qr !== null && $qr !== '') {
                return ['qr', $qr];
            }

            return ['nombre', mb_strtolower(trim($nombre ?? ''))];
        };

        $porGrupo = $evaluaciones->groupBy(function (EvaluacionOwd $evaluacion) use ($identidad): string {
            return serialize([
                ...$identidad($evaluacion->evaluador_colaborador_id, $evaluacion->qr_safety_evaluador, $evaluacion->evaluador),
                ...$identidad($evaluacion->colaborador_id, $evaluacion->qr_safety, $evaluacion->evaluado),
            ]);
        });

        $grupos->setCollection($filasGrupo->values()->map(function ($grupo, int $indice) use ($porGrupo) {
            $clave = serialize([
                (string) $grupo->evaluador_tipo,
                (string) $grupo->evaluador_valor,
                (string) $grupo->evaluado_tipo,
                (string) $grupo->evaluado_valor,
            ]);
            $evaluacionesDelGrupo = $porGrupo->get($clave, collect());
            $primeraEvaluacion = $evaluacionesDelGrupo->first();

            return [
                'id' => "grupo-{$indice}-".base64_encode($clave),
                'evaluado' => $primeraEvaluacion?->colaborador
                    ? trim($primeraEvaluacion->colaborador->nombres.' '.$primeraEvaluacion->colaborador->apellidos)
                    : ($primeraEvaluacion?->evaluado ?? '—'),
                'evaluador' => $primeraEvaluacion?->evaluadorColaborador
                    ? trim($primeraEvaluacion->evaluadorColaborador->nombres.' '.$primeraEvaluacion->evaluadorColaborador->apellidos)
                    : ($primeraEvaluacion?->evaluador ?? '—'),
                'evaluaciones_count' => (int) $grupo->evaluaciones_count,
                'ultima_fecha' => $grupo->ultima_fecha,
                'evaluaciones' => $evaluacionesDelGrupo->map(fn (EvaluacionOwd $evaluacion) => [
                    'id' => $evaluacion->id,
                    'pillar' => $evaluacion->pillar,
                    'preguntas_filtradas_count' => $evaluacion->preguntas_filtradas_count,
                ])->values(),
            ];
        }));

        return Inertia::render('seguridad/evaluaciones-owd/index', [
            'grupos' => $grupos,
            'filters' => $filtros,
            'catalogos' => $this->catalogosFiltro(),
            'cumplimientoPorPillar' => $indicadoresService->cumplimientoPorPillar($fechaDesde, $fechaHasta),
            'cumplimientoPorProceso' => $indicadoresService->cumplimientoPorProceso($fechaDesde, $fechaHasta),
            'tareasMasIncumplidas' => $indicadoresService->tareasMasIncumplidas($fechaDesde, $fechaHasta),
        ]);
    }

    public function show(EvaluacionOwd $evaluacionOwd): Response
    {
        $evaluacionOwd->load(['colaborador', 'evaluadorColaborador', 'preguntas.planAccion']);

        return Inertia::render('seguridad/evaluaciones-owd/show', [
            'evaluacionOwd' => $evaluacionOwd,
        ]);
    }

    public function incumplimientos(Request $request): Response
    {
        $filtros = $request->only(['mes', 'anio', 'pillar', 'agencia', 'proceso']);

        $base = EvaluacionOwdPregunta::query()
            ->whereNotIn('puntuacion', ['OK', 'Not Applicable'])
            ->whereHas('evaluacionOwd', function ($query) use ($filtros) {
                $query
                    ->when($filtros['mes'] ?? null, fn ($q, $v) => $q->whereMonth('fecha_evaluacion', $v))
                    ->when($filtros['anio'] ?? null, fn ($q, $v) => $q->whereYear('fecha_evaluacion', $v))
                    ->when($filtros['pillar'] ?? null, fn ($q, $v) => $q->where('pillar', $v))
                    ->when($filtros['agencia'] ?? null, fn ($q, $v) => $q->where('agencia', $v))
                    ->when($filtros['proceso'] ?? null, fn ($q, $v) => $q->where('proceso', 'like', "%{$v}%"));
            });

        $porTarea = (clone $base)
            ->select('tarea', DB::raw('count(*) as total'))
            ->groupBy('tarea')
            ->orderByDesc('total')
            ->limit(15)
            ->get();

        $detalle = (clone $base)
            ->with(['evaluacionOwd.colaborador:id,nombres,apellidos'])
            ->orderByDesc(EvaluacionOwd::select('fecha_evaluacion')->whereColumn('id', 'evaluacion_owd_preguntas.evaluacion_owd_id'))
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('seguridad/evaluaciones-owd/incumplimientos', [
            'filtros' => $filtros,
            'porTarea' => $porTarea,
            'detalle' => $detalle,
            'catalogos' => $this->catalogosFiltro(),
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function catalogosFiltro(): array
    {
        return collect(['bu', 'pais', 'region', 'uen', 'agencia', 'type', 'pillar'])
            ->mapWithKeys(fn ($campo) => [
                $campo => EvaluacionOwd::query()->whereNotNull($campo)->where($campo, '!=', '')
                    ->distinct()->orderBy($campo)->pluck($campo)->values()->all(),
            ])->all();
    }
}
