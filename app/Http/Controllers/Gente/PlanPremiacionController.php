<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\Inspeccion5sCumplimientoService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlanPremiacionController extends Controller
{
    public const META_BASE    = 32; // Meta anual total de ACIs
    public const META_MENSUAL = 4;  // Meta mensual para calificación (÷ 4 × 100)

    /** Umbral de adherencia (%) para aprobar cada checklist (Pre y Post). */
    public const UMBRAL_CHECKLIST = 90;

    private function centroSeleccionado(Request $request): ?string
    {
        $centro = strtoupper(trim($request->string('centro')->toString()));

        return in_array($centro, ['UC', 'UD'], true) ? $centro : null;
    }

    private function centroRequerido(Request $request): string
    {
        $centro = $this->centroSeleccionado($request);
        abort_if($centro === null, 404, 'Selecciona el centro UC o UD para consultar Plan Premiación.');

        return $centro;
    }

    private function monthExpression(): \Closure
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return fn (string $column) => $isSqlite
            ? DB::raw("cast(strftime('%m', {$column}) as integer)")
            : DB::raw("MONTH({$column})");
    }

    private function periodoHastaHoy(int $mes, int $anio): array
    {
        $hoy = Carbon::today();

        if ($anio > $hoy->year || ($anio === $hoy->year && $mes > $hoy->month)) {
            return [$hoy->month, $hoy->year];
        }

        return [$mes, $anio];
    }

    private function limitarFechasHastaHoy($query, string $columna, int $anio, array $meses): void
    {
        $hoy = Carbon::today();

        if ($anio === $hoy->year && in_array($hoy->month, $meses, true)) {
            $query->whereDate($columna, '<=', $hoy->toDateString());
        }
    }

    private function periodoEsFuturo(int $mes, int $anio): bool
    {
        $hoy = Carbon::today();

        return $anio > $hoy->year || ($anio === $hoy->year && $mes > $hoy->month);
    }

    private function mesesChecklistHastaHoy(string $mesesChecklistStr, int $mes, int $anio): array
    {
        $meses = array_values(array_filter(
            array_map('intval', explode(',', $mesesChecklistStr)),
            fn ($mesSeleccionado) => $mesSeleccionado >= 1 && $mesSeleccionado <= 12
        ));

        if (empty($meses)) {
            $meses = [$mes];
        }

        $hoy = Carbon::today();
        if ($anio === $hoy->year) {
            $meses = array_values(array_filter(
                $meses,
                fn ($mesSeleccionado) => $mesSeleccionado <= $hoy->month
            ));
        }

        return $meses ?: [$mes];
    }

    private function colaboradoresDelCentroReparto(int $mes, int $anio, string $centro): array
    {
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);
        $ids = [];
        $cedulas = [];
        $monthExpr = $this->monthExpression();

        if (\Illuminate\Support\Facades\Schema::hasTable('modulaciones')) {
            $modulacionesQuery = DB::table('modulaciones')
                ->where('centro', $centro)
                ->whereIn($monthExpr('fecha'), [$mes])
                ->whereYear('fecha', $anio);
            $this->limitarFechasHastaHoy($modulacionesQuery, 'fecha', $anio, [$mes]);
            $modulaciones = $modulacionesQuery->get(['id']);

            if ($modulaciones->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('modulacion_items')) {
                $items = DB::table('modulacion_items')
                    ->whereIn('modulacion_id', $modulaciones->pluck('id'))
                    ->get(['colaborador_id', 'cedula', 'tripulacion']);

                foreach ($items as $item) {
                    if (! empty($item->colaborador_id)) {
                        $ids[(int) $item->colaborador_id] = true;
                    }
                    if (! empty($item->cedula)) {
                        $cedulas[$this->normalizarDocumento($item->cedula)] = true;
                    }

                    $tripulacion = json_decode((string) $item->tripulacion, true);
                    if (is_array($tripulacion)) {
                        foreach ($tripulacion as $miembro) {
                            if (! is_array($miembro)) {
                                continue;
                            }
                            if (! empty($miembro['colaborador_id'])) {
                                $ids[(int) $miembro['colaborador_id']] = true;
                            }
                            if (! empty($miembro['cedula'])) {
                                $cedulas[$this->normalizarDocumento($miembro['cedula'])] = true;
                            }
                        }
                    }
                }
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('eventos_tripulacion')
            && \Illuminate\Support\Facades\Schema::hasColumn('eventos_tripulacion', 'centro')) {
            $eventosQuery = DB::table('eventos_tripulacion')
                ->whereMonth('fecha', $mes)
                ->whereYear('fecha', $anio)
                ->where('centro', $centro);
            $this->limitarFechasHastaHoy($eventosQuery, 'fecha', $anio, [$mes]);
            $eventos = $eventosQuery->get(['documento']);

            foreach ($eventos as $evento) {
                if (! empty($evento->documento)) {
                    $cedulas[$this->normalizarDocumento($evento->documento)] = true;
                }
            }
        }

        return [
            'ids' => array_keys($ids),
            'cedulas' => array_keys($cedulas),
        ];
    }

    private function normalizarDocumento($documento): string
    {
        return preg_replace('/[^A-Za-z0-9]/', '', mb_strtoupper(trim((string) $documento), 'UTF-8')) ?? '';
    }

    public function index(Request $request): Response
    {
        $mes  = $request->integer('mes')  ?: (int) now()->month;
        $anio = $request->integer('anio') ?: (int) now()->year;
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);
        $search      = $request->string('search')->trim()->toString();
        $filtroCargo = $request->string('cargo')->trim()->toString();
        $filtroEstado = $request->string('estado')->trim()->toString();
        $mesesChecklistStr = $request->string('meses_checklist')->trim()->toString();
        $mesesChecklistStr = implode(',', $this->mesesChecklistHastaHoy($mesesChecklistStr, $mes, $anio));
        $centro = $this->centroSeleccionado($request);

        if ($centro !== null) {
            ['todosCalculados' => $todosCatalogo, 'totalAcisMes' => $totalAcisMes] =
                $this->buildFilasFinales($mes, $anio, $centro, '', $mesesChecklistStr);
        } else {
            $todosCatalogo = collect();
            $totalAcisMes = 0;
        }

        $todosCalculados = $todosCatalogo;

        if ($search !== '') {
            $busqueda = mb_strtolower($search, 'UTF-8');
            $todosCalculados = $todosCalculados->filter(function ($row) use ($busqueda) {
                return str_contains(mb_strtolower((string) ($row['nombre_completo'] ?? ''), 'UTF-8'), $busqueda)
                    || str_contains(mb_strtolower((string) ($row['cedula'] ?? ''), 'UTF-8'), $busqueda)
                    || str_contains(mb_strtolower((string) ($row['cargo'] ?? ''), 'UTF-8'), $busqueda)
                    || str_contains(mb_strtolower((string) ($row['area'] ?? ''), 'UTF-8'), $busqueda);
            })->values();
        }

        if ($filtroCargo !== '') {
            $cargosFiltrados = array_values(array_filter(
                array_map(
                    fn ($cargo) => mb_strtoupper(trim($cargo), 'UTF-8'),
                    explode(',', $filtroCargo)
                ),
                fn ($cargo) => $cargo !== '' && $cargo !== 'TODOS'
            ));

            if (! empty($cargosFiltrados)) {
                $todosCalculados = $todosCalculados->filter(function ($row) use ($cargosFiltrados) {
                    $cargo = mb_strtoupper(trim((string) ($row['cargo'] ?? '')), 'UTF-8');
                    return in_array($cargo, $cargosFiltrados, true);
                })->values();
            }
        }

        $cargosDisponibles = $todosCatalogo
            ->pluck('cargo')
            ->filter(fn ($cargo) => $cargo !== null && trim((string) $cargo) !== '')
            ->map(fn ($cargo) => mb_strtoupper(trim((string) $cargo), 'UTF-8'))
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        $totalPoblacion        = $todosCalculados->count();
        $cumplenMetaCount      = $todosCalculados->where('cumple', true)->count();
        $enProgresoCount       = $todosCalculados->where('estado', 'en_progreso')->count();
        $sinParticipacionCount = $todosCalculados->where('estado', 'sin_participacion')->count();
        $promedioPorcentaje    = $totalPoblacion > 0 ? round($todosCalculados->avg('porcentaje'), 1) : 0.0;

        $top3    = $todosCalculados->sortByDesc('calificacion_total')->values()->take(3)->all();
        $peores2 = $todosCalculados->sortBy('calificacion_total')->values()->take(2)->all();

        $filasFiltradas = $todosCalculados;
        if (in_array($filtroEstado, ['meta_alcanzada', 'en_progreso', 'sin_participacion'], true)) {
            $filasFiltradas = $filasFiltradas->where('estado', $filtroEstado)->values();
        }

        $filasFinales = $filasFiltradas->sortByDesc('calificacion_total')->values()->all();

        return Inertia::render('gente/plan-premiacion/index', [
            'colaboradores' => $filasFinales,
            'resumen' => [
                'meta_base'            => self::META_BASE,
                'total_colaboradores'  => $totalPoblacion,
                'total_acis_mes'       => $totalAcisMes,
                'cumplen_meta'         => $cumplenMetaCount,
                'en_progreso'          => $enProgresoCount,
                'sin_participacion'    => $sinParticipacionCount,
                'promedio_porcentaje'  => $promedioPorcentaje,
            ],
            'top3'    => $top3,
            'peores2' => $peores2,
            'cargos'  => $cargosDisponibles,
            'umbral_checklist' => self::UMBRAL_CHECKLIST,
            'puede_editar' => $request->user()?->hasAnyRole(['Administrador', 'Gente']) ?? false,
            'filters' => [
                'mes'             => $mes,
                'anio'            => $anio,
                'search'          => $search,
                'estado'          => $filtroEstado,
                'cargo'           => $filtroCargo,
                'meses_checklist' => $mesesChecklistStr,
                'centro'          => $centro,
            ],
        ]);
    }

    /**
     * Calcula todas las filas del Plan Premiación para un período dado.
     * Usado tanto por index() (vista web) como por exportar() (Excel),
     * garantizando que ambos muestren exactamente los mismos datos.
     *
     * @return array{todosCalculados: \Illuminate\Support\Collection, totalAcisMes: int}
     */
    private function buildFilasFinales(
        int $mes,
        int $anio,
        string $centro,
        string $filtroCargo = '',
        string $mesesChecklistStr = ''
    ): array {
        $centro = strtoupper(trim($centro));
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);

        $cargosSeleccionados = array_values(array_filter(
            array_map(fn ($c) => mb_strtoupper(trim($c), 'UTF-8'), explode(',', $filtroCargo)),
            fn ($c) => $c !== '' && $c !== 'TODOS'
        ));

        $mesesSeleccionados = $this->mesesChecklistHastaHoy($mesesChecklistStr, $mes, $anio);
        $mesesChecklist = $mesesSeleccionados;

        // 1. Colaboradores activos del área Operativa
        $queryColaboradores = Colaborador::query()
            ->where('is_active', true)
            ->whereRaw("LOWER(TRIM(area)) = 'operativa'")
            ->select(['id', 'cedula', 'nombres', 'apellidos', 'cargo', 'area', 'centro', 'codigo_qr_skap', 'imagen']);

        if (!empty($cargosSeleccionados)) {
            $queryColaboradores->where(function ($query) use ($cargosSeleccionados) {
                foreach ($cargosSeleccionados as $cargo) {
                    $query->orWhereRaw("UPPER(TRIM(cargo)) = ?", [$cargo]);
                }
            });
        }

        $colaboradoresCandidatos = $queryColaboradores->get();
        $requiereEvidenciaCentro = $colaboradoresCandidatos->contains(
            fn ($colaborador) => trim((string) $colaborador->centro) === ''
        );
        $evidenciaCentro = $requiereEvidenciaCentro
            ? $this->colaboradoresDelCentroReparto($mes, $anio, $centro)
            : ['ids' => [], 'cedulas' => []];
        $evidenciaOtroCentro = $requiereEvidenciaCentro
            ? $this->colaboradoresDelCentroReparto($mes, $anio, $centro === 'UC' ? 'UD' : 'UC')
            : ['ids' => [], 'cedulas' => []];

        $idsCentro = array_fill_keys($evidenciaCentro['ids'], true);
        $cedulasCentro = array_fill_keys($evidenciaCentro['cedulas'], true);
        $idsOtroCentro = array_fill_keys($evidenciaOtroCentro['ids'], true);
        $cedulasOtroCentro = array_fill_keys($evidenciaOtroCentro['cedulas'], true);

        $colaboradores = $colaboradoresCandidatos->filter(function ($colaborador) use (
            $centro,
            $idsCentro,
            $cedulasCentro,
            $idsOtroCentro,
            $cedulasOtroCentro
        ) {
            $centroAsignado = strtoupper(trim((string) $colaborador->centro));
            if (in_array($centroAsignado, ['UC', 'UD'], true)) {
                return $centroAsignado === $centro;
            }
            if ($centroAsignado !== '') {
                return false;
            }

            $enEsteCentro = $this->evidenciaIncluyeColaborador($colaborador, $idsCentro, $cedulasCentro);
            $enOtroCentro = $this->evidenciaIncluyeColaborador($colaborador, $idsOtroCentro, $cedulasOtroCentro);

            return $enEsteCentro && ! $enOtroCentro;
        })->values();

        $monthExpr = $this->monthExpression();

        // 2. Conteo de ACIs
        $conteosQuery = Aci::whereIn($monthExpr('fecha_incidente'), $mesesSeleccionados)
            ->whereYear('fecha_incidente', $anio);
        $this->limitarFechasHastaHoy($conteosQuery, 'fecha_incidente', $anio, $mesesSeleccionados);
        $conteosPorColaborador = $conteosQuery
            ->whereNotNull('colaborador_id')
            ->select('colaborador_id', DB::raw('count(*) as total'))
            ->groupBy('colaborador_id')
            ->pluck('total', 'colaborador_id');

        // 3. OWD Ruta
        $preguntasRutaQuery = DB::table('evaluacion_owd_preguntas')
            ->join('evaluaciones_owd', 'evaluacion_owd_preguntas.evaluacion_owd_id', '=', 'evaluaciones_owd.id')
            ->whereIn($monthExpr('evaluaciones_owd.fecha_evaluacion'), $mesesSeleccionados)
            ->whereYear('evaluaciones_owd.fecha_evaluacion', $anio);
        $this->limitarFechasHastaHoy($preguntasRutaQuery, 'evaluaciones_owd.fecha_evaluacion', $anio, $mesesSeleccionados);
        $preguntasRutaRaw = $preguntasRutaQuery
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = 'ruta'")
                  ->orWhereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = '\"ruta\"'")
                  ->orWhereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = '[\"ruta\"]'");
            })
            ->select('evaluaciones_owd.colaborador_id', 'evaluaciones_owd.qr_safety', 'evaluacion_owd_preguntas.puntuacion')
            ->get();

        $colaboradoresPorQrOwd = Colaborador::whereNotNull('codigo_qr_skap')
            ->select(['id', 'codigo_qr_skap'])->get()->keyBy('codigo_qr_skap');

        $preguntasRutaPorColaborador = $preguntasRutaRaw->groupBy(function ($p) use ($colaboradoresPorQrOwd) {
            if ($p->colaborador_id) return $p->colaborador_id;
            $colab = $colaboradoresPorQrOwd->get($p->qr_safety);
            return $colab ? $colab->id : null;
        })->filter(fn ($grupo, $key) => $key !== null);

        // 4. Calificaciones
        $promediosCalificaciones = DB::table('colaborador_calificaciones')
            ->whereNotNull('nota_modulo')
            ->where(function ($q) use ($centro) {
                $q->whereRaw("UPPER(TRIM(centro_distribucion)) = ?", [$centro]);
                if ($centro === 'UD') {
                    $q->orWhereNull('centro_distribucion');
                }
            })
            ->whereDate('created_at', '<=', Carbon::today()->toDateString())
            ->select('identificacion', DB::raw('AVG(nota_modulo) as promedio_nota'))
            ->groupBy('identificacion')
            ->pluck('promedio_nota', 'identificacion');

        // 5. DPO Academy — solo datos del período
        $normStr = function ($txt) {
            $str = mb_strtoupper(trim((string) $txt), 'UTF-8');
            $str = str_replace(['Á','É','Í','Ó','Ú','Ü','Ñ'], ['A','E','I','O','U','U','N'], $str);
            return preg_replace('/[^A-Z0-9]/', '', $str) ?? $str;
        };

        $registrosDpo = DB::table('dpo_academy')
            ->whereIn('mes', $mesesSeleccionados)
            ->where('anio', $anio)
            ->whereDate('created_at', '<=', Carbon::today()->toDateString())
            ->where(function ($q) use ($centro) {
                $q->whereRaw("UPPER(TRIM(centro)) = ?", [$centro]);
                if ($centro === 'UD') {
                    $q->orWhereNull('centro');
                }
            })
            ->select(['colaborador_id', 'qr_safety', 'nombre'])
            ->get();

        $dpoColaboradorIds = $registrosDpo->pluck('colaborador_id')->filter()->unique()->flip()->toArray();
        $dpoQrSafetySet = [];
        $dpoNombresSet  = [];
        foreach ($registrosDpo as $r) {
            if ($r->qr_safety) $dpoQrSafetySet[$normStr($r->qr_safety)] = true;
            if ($r->nombre)    $dpoNombresSet[$normStr($r->nombre)]      = true;
        }

        // 6. Malas Marcaciones — solo datos del período
        $correccionesQuery = DB::table('correcciones_marcaciones')
            ->whereIn($monthExpr('fecha'), $mesesSeleccionados)
            ->whereYear('fecha', $anio)
            ->where(function ($q) use ($centro) {
                $q->whereRaw("UPPER(TRIM(centro_costo)) = ?", [$centro]);
                if ($centro === 'UD') {
                    $q->orWhereNull('centro_costo');
                }
            });
        $this->limitarFechasHastaHoy($correccionesQuery, 'fecha', $anio, $mesesSeleccionados);
        $correccionesQuery = $correccionesQuery->get(['identificacion', 'nombre_completo']);

        $malasMarcacionesIdentificacionesSet = [];
        $malasMarcacionesNombresSet          = [];
        foreach ($correccionesQuery as $r) {
            if (!empty($r->identificacion))  $malasMarcacionesIdentificacionesSet[$normStr($r->identificacion)]  = true;
            if (!empty($r->nombre_completo)) $malasMarcacionesNombresSet[$normStr($r->nombre_completo)]          = true;
        }

        // 8. Eventos Tripulación — solo datos del período
        $hayPlaneacionesCentro = false;
        if (\Illuminate\Support\Facades\Schema::hasTable('modulaciones')) {
            $planeacionesQuery = DB::table('modulaciones')
                ->where('centro', $centro)
                ->whereIn($monthExpr('fecha'), $mesesChecklist)
                ->whereYear('fecha', $anio);
            $this->limitarFechasHastaHoy($planeacionesQuery, 'fecha', $anio, $mesesChecklist);
            $hayPlaneacionesCentro = $planeacionesQuery->exists();
        }

        $eventosTripulacionQuery = DB::table('eventos_tripulacion')
            ->whereIn($monthExpr('fecha'), $mesesChecklist)
            ->whereYear('fecha', $anio)
            ->when(
                $hayPlaneacionesCentro,
                fn ($q) => $q->whereExists(function ($sub) use ($centro) {
                    $sub->select(DB::raw(1))
                        ->from('modulaciones')
                        ->whereColumn('modulaciones.fecha', 'eventos_tripulacion.fecha')
                        ->where('modulaciones.centro', $centro);
                })
            );
        $this->limitarFechasHastaHoy($eventosTripulacionQuery, 'eventos_tripulacion.fecha', $anio, $mesesChecklist);
        $eventosTripulacionRaw = $eventosTripulacionQuery
            ->get(['documento','nombre','rechazos','adherencia_tiempo','rmd','adherencia_checklist_pre','adherencia_checklist_post']);

        $rechazosPorDocumento = []; $rechazosPorNombre = [];
        $adherenciaTiempoPorDocumento = []; $adherenciaTiempoPorNombre = [];
        $rmdPorDocumento = []; $rmdPorNombre = [];
        $checklistPrePorDocumento = []; $checklistPrePorNombre = [];
        $checklistPostPorDocumento = []; $checklistPostPorNombre = [];

        foreach ($eventosTripulacionRaw as $row) {
            $docKey = !empty($row->documento) ? $normStr($row->documento) : null;
            $nomKey = !empty($row->nombre)    ? $normStr($row->nombre)    : null;

            if ($row->rechazos !== null) {
                $val = (float) $row->rechazos;
                if ($docKey) $rechazosPorDocumento[$docKey][] = $val;
                if ($nomKey) $rechazosPorNombre[$nomKey][]    = $val;
            }
            if ($row->adherencia_tiempo !== null) {
                $val = (float) $row->adherencia_tiempo;
                if ($docKey) $adherenciaTiempoPorDocumento[$docKey][] = $val;
                if ($nomKey) $adherenciaTiempoPorNombre[$nomKey][]    = $val;
            }
            if ($row->rmd !== null && is_numeric($row->rmd)) {
                $val = (float) $row->rmd;
                if ($docKey) $rmdPorDocumento[$docKey][] = $val;
                if ($nomKey) $rmdPorNombre[$nomKey][]    = $val;
            }
            if ($row->adherencia_checklist_pre !== null) {
                $val = (float) $row->adherencia_checklist_pre;
                if ($docKey) $checklistPrePorDocumento[$docKey][] = $val;
                if ($nomKey) $checklistPrePorNombre[$nomKey][]    = $val;
            }
            if ($row->adherencia_checklist_post !== null) {
                $val = (float) $row->adherencia_checklist_post;
                if ($docKey) $checklistPostPorDocumento[$docKey][] = $val;
                if ($nomKey) $checklistPostPorNombre[$nomKey][]    = $val;
            }
        }

        // 9. SAC — solo datos del período
        $sacQuery = DB::table('sac')
            ->whereIn($monthExpr('fecha'), $mesesSeleccionados)
            ->whereYear('fecha', $anio);
        $this->limitarFechasHastaHoy($sacQuery, 'fecha', $anio, $mesesSeleccionados);
        $sacRaw = $sacQuery->get(['colaborador_id', 'responsable', 'cumplimiento_cierre', 'aplica']);

        $sacPorColaboradorId = [];
        $sacPorResponsable   = [];
        foreach ($sacRaw as $row) {
            $cumplio = false;
            if (!empty($row->cumplimiento_cierre)) {
                $c = mb_strtoupper(trim($row->cumplimiento_cierre), 'UTF-8');
                if (str_contains($c, 'TIEMPO') || str_contains($c, 'SI') || str_contains($c, '100')) {
                    $cumplio = true;
                }
            }
            $val = $cumplio ? 100.0 : 0.0;
            if (!empty($row->colaborador_id)) $sacPorColaboradorId[$row->colaborador_id][] = $val;
            if (!empty($row->responsable))    $sacPorResponsable[$normStr($row->responsable)][] = $val;
        }

        $totalAcisQuery = Aci::whereMonth('fecha_incidente', $mes)
            ->whereYear('fecha_incidente', $anio);
        $this->limitarFechasHastaHoy($totalAcisQuery, 'fecha_incidente', $anio, [$mes]);
        $totalAcisMes = $totalAcisQuery
            ->whereIn('colaborador_id', $colaboradores->pluck('id'))
            ->count();

        // 10. Checklists manuales
        $checklistsManuales = ChecklistPlanPremiacion::whereIn('colaborador_id', $colaboradores->pluck('id'))
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->get()
            ->keyBy('colaborador_id');

        // 10b. Cumplimiento Inspección 5S por colaborador (un único query batch)
        $listadoParaServicio = $colaboradores->map(fn ($c) => [
            'id'     => $c->id,
            'cedula' => $c->cedula,
        ])->all();
        $cumplimiento5s = (new Inspeccion5sCumplimientoService())->calcularPorPeriodo(
            $listadoParaServicio,
            $mes,
            $anio,
            $centro
        );

        // 11. Procesar datos por colaborador
        $todosCalculados = $colaboradores->map(function ($colaborador) use (
            $conteosPorColaborador, $preguntasRutaPorColaborador, $promediosCalificaciones,
            $dpoColaboradorIds, $dpoQrSafetySet, $dpoNombresSet,
            $malasMarcacionesIdentificacionesSet, $malasMarcacionesNombresSet,
            $rechazosPorDocumento, $rechazosPorNombre,
            $adherenciaTiempoPorDocumento, $adherenciaTiempoPorNombre,
            $rmdPorDocumento, $rmdPorNombre,
            $checklistPrePorDocumento, $checklistPrePorNombre,
            $checklistPostPorDocumento, $checklistPostPorNombre,
            $sacPorColaboradorId, $sacPorResponsable,
            $checklistsManuales, $normStr, $centro, $cumplimiento5s
        ) {
            $aciRealizadas = (int) ($conteosPorColaborador[$colaborador->id] ?? 0);
            $porcentaje    = min(100.0, round(($aciRealizadas / self::META_BASE) * 100, 1));
            $faltantes     = max(0, self::META_BASE - $aciRealizadas);
            $cumple        = $aciRealizadas >= self::META_BASE;
            $estadoStr     = $cumple ? 'meta_alcanzada' : ($aciRealizadas > 0 ? 'en_progreso' : 'sin_participacion');

            // OWD Ruta — binario
            $preguntasRuta   = $preguntasRutaPorColaborador->get($colaborador->id, collect());
            $okRuta          = $preguntasRuta->filter(fn ($p) => str_contains(strtolower((string) $p->puntuacion), 'ok') && !str_contains(strtolower((string) $p->puntuacion), 'no ok') && !str_contains(strtolower((string) $p->puntuacion), 'not'))->count();
            $noOkRuta        = $preguntasRuta->filter(fn ($p) => str_contains(strtolower((string) $p->puntuacion), 'no ok') || str_contains(strtolower((string) $p->puntuacion), 'nook'))->count();
            $totalAplicables = $okRuta + $noOkRuta;

            if ($totalAplicables > 0) {
                $porcentajeOwdRuta      = $noOkRuta > 0 ? 0.0 : 100.0;
                $porcentajeOwdRutaLabel = "{$porcentajeOwdRuta}%";
            } else {
                $porcentajeOwdRuta      = null;
                $porcentajeOwdRutaLabel = 'N/A';
            }

            // Calificaciones
            $promedioCalificacionRaw = $promediosCalificaciones[$colaborador->cedula] ?? null;
            if ($promedioCalificacionRaw !== null) {
                $promedioCalificacion      = round((float) $promedioCalificacionRaw, 1);
                $promedioCalificacionLabel = "{$promedioCalificacion}%";
            } else {
                $promedioCalificacion      = null;
                $promedioCalificacionLabel = 'N/A';
            }

            // DPO
            $estaEnDpo = isset($dpoColaboradorIds[$colaborador->id]);
            if (!$estaEnDpo && !empty($colaborador->codigo_qr_skap)) $estaEnDpo = isset($dpoQrSafetySet[$normStr($colaborador->codigo_qr_skap)]);
            if (!$estaEnDpo && !empty($colaborador->cedula))          $estaEnDpo = isset($dpoQrSafetySet[$normStr($colaborador->cedula)]) || isset($dpoNombresSet[$normStr($colaborador->cedula)]);
            if (!$estaEnDpo && !empty($colaborador->nombre_completo)) $estaEnDpo = isset($dpoNombresSet[$normStr($colaborador->nombre_completo)]);
            $porcentajeDpo      = $estaEnDpo ? 0.0 : 100.0;
            $porcentajeDpoLabel = $estaEnDpo ? '0%' : '100%';

            // Ausentismo
            $manualAusentismo       = $checklistsManuales->get($colaborador->id);
            $ausentismoAprobadoUc   = $manualAusentismo ? (bool) $manualAusentismo->ausentismo_ok : true;
            $ausentismoAprobadoUd   = (bool) ($manualAusentismo?->ausentismo_ud_ok ?? true);
            $llegadasTardeAprobado  = (bool) ($manualAusentismo?->llegadas_tarde_ok ?? true);
            $ausentismoAprobado     = $centro === 'UD' ? $ausentismoAprobadoUd : $ausentismoAprobadoUc;
            $porcentajeAusentismo   = $ausentismoAprobado ? 100.0 : 0.0;
            $porcentajeAusentismoLabel = $ausentismoAprobado ? '100%' : '0%';
            $porcentajeLlegadasTarde = $llegadasTardeAprobado ? 100.0 : 0.0;
            $porcentajeLlegadasTardeLabel = $llegadasTardeAprobado ? '100%' : '0%';

            // Malas Marcaciones
            $estaEnMalasMarcaciones = false;
            if (!empty($colaborador->cedula))           $estaEnMalasMarcaciones = isset($malasMarcacionesIdentificacionesSet[$normStr($colaborador->cedula)]);
            if (!$estaEnMalasMarcaciones && !empty($colaborador->codigo_qr_skap)) $estaEnMalasMarcaciones = isset($malasMarcacionesIdentificacionesSet[$normStr($colaborador->codigo_qr_skap)]);
            if (!$estaEnMalasMarcaciones && !empty($colaborador->nombre_completo)) $estaEnMalasMarcaciones = isset($malasMarcacionesNombresSet[$normStr($colaborador->nombre_completo)]);
            $porcentajeMalasMarcaciones      = $estaEnMalasMarcaciones ? 0.0 : 100.0;
            $porcentajeMalasMarcacionesLabel = $estaEnMalasMarcaciones ? '0%' : '100%';

            // Helper de coincidencia
            $getMetricVals = function ($docMap, $nomMap) use ($colaborador, $normStr) {
                $vals = !empty($colaborador->cedula) ? ($docMap[$normStr($colaborador->cedula)] ?? null) : null;
                if ($vals === null && !empty($colaborador->codigo_qr_skap)) $vals = $docMap[$normStr($colaborador->codigo_qr_skap)] ?? null;
                if ($vals === null && !empty($colaborador->nombre_completo)) $vals = $nomMap[$normStr($colaborador->nombre_completo)] ?? null;
                return $vals;
            };

            // Rechazos
            // Promedio aritmético de los % diarios (misma fórmula que
            // compensacion-variable-diaria): Σ rechazo_diario_i / N días.
            // Se compara SIN redondear contra la meta 2.4% para no voltear
            // casos límite (ej: 2.44 no debe redondearse a 2.4).
            $valsRechazos = $getMetricVals($rechazosPorDocumento, $rechazosPorNombre);
            if (!empty($valsRechazos)) {
                $promedioRechazosRaw   = array_sum($valsRechazos) / count($valsRechazos);
                $porcentajeRechazos    = round($promedioRechazosRaw, 2);
                $porcentajeRechazosRaw = $promedioRechazosRaw;
                $porcentajeRechazosLabel = "{$porcentajeRechazos}%";
            } else {
                $porcentajeRechazos      = null;
                $porcentajeRechazosRaw   = null;
                $porcentajeRechazosLabel = 'N/A';
            }

            // Adherencia Tiempo
            $valsAdherenciaTiempo = $getMetricVals($adherenciaTiempoPorDocumento, $adherenciaTiempoPorNombre);
            if (!empty($valsAdherenciaTiempo)) {
                $porcentajeAdherenciaTiempo      = round(array_sum($valsAdherenciaTiempo) / count($valsAdherenciaTiempo), 1);
                $porcentajeAdherenciaTiempoLabel = "{$porcentajeAdherenciaTiempo}%";
            } else {
                $porcentajeAdherenciaTiempo      = null;
                $porcentajeAdherenciaTiempoLabel = 'N/A';
            }

            // RMD
            $valsRmd = $getMetricVals($rmdPorDocumento, $rmdPorNombre);
            if (!empty($valsRmd)) {
                $promedioRmd      = round(array_sum($valsRmd) / count($valsRmd), 1);
                $promedioRmdLabel = "{$promedioRmd}";
            } else {
                $promedioRmd      = null;
                $promedioRmdLabel = 'N/A';
            }

            // Checklist Pre/Post — solo Conductores
            $esConductor = str_contains(strtoupper((string) ($colaborador->cargo ?? '')), 'CONDUCTOR');
            $manualCheck = $checklistsManuales->get($colaborador->id);
            if ($esConductor) {
                $clPreAprobado    = $manualCheck ? (bool) $manualCheck->cl_pre  : true;
                $clPostAprobado   = $manualCheck ? (bool) $manualCheck->cl_post : true;
                $porcentajeChecklistPre      = $clPreAprobado  ? 100.0 : 0.0;
                $porcentajeChecklistPreLabel = $clPreAprobado  ? 'Aprobado' : 'No Aprobado';
                $porcentajeChecklistPost      = $clPostAprobado ? 100.0 : 0.0;
                $porcentajeChecklistPostLabel = $clPostAprobado ? 'Aprobado' : 'No Aprobado';
                $promedioClPre  = null;
                $promedioClPost = null;
            } else {
                $promedioClPre  = null; $porcentajeChecklistPre  = null; $porcentajeChecklistPreLabel  = 'N/A';
                $promedioClPost = null; $porcentajeChecklistPost = null; $porcentajeChecklistPostLabel = 'N/A';
            }

            // Resultado Seguridad (35 pts)
            $pausasActivasOk = (bool) ($manualCheck?->pausas_activas_ok ?? false);
            $eppOk = (bool) ($manualCheck?->epp_ok ?? false);
            if ($centro === 'UD') {
                $resultadoVal = round(($pausasActivasOk ? 17.5 : 0) + ($eppOk ? 17.5 : 0), 1);
            } else {
                $calAci            = min((float) $porcentaje, 100) / 100;
                $calOwd            = $porcentajeOwdRuta      !== null ? min((float) $porcentajeOwdRuta, 100)      / 100 : null;
                $calCapacitaciones = $promedioCalificacion   !== null ? min((float) $promedioCalificacion, 100)   / 100 : null;
                $pesoAci = 10; $pesoOwd = 15; $pesoCal = 10;
                $puntosSeg  = ($calAci * $pesoAci) + ($calOwd !== null ? $calOwd * $pesoOwd : 0) + ($calCapacitaciones !== null ? $calCapacitaciones * $pesoCal : 0);
                $pesoMaxSeg = $pesoAci + ($calOwd !== null ? $pesoOwd : 0) + ($calCapacitaciones !== null ? $pesoCal : 0);
                $resultadoVal = $pesoMaxSeg > 0 ? round(($puntosSeg / $pesoMaxSeg) * 35, 1) : 0.0;
            }
            $resultadoLabel = "{$resultadoVal}%";

            // Resultado Gente (15 pts)
            if ($centro === 'UD') {
                $resultadoAsistenciaVal = round(
                    (($porcentajeAusentismo >= 100) ? 7.5 : 0)
                    + (($porcentajeLlegadasTarde >= 100) ? 7.5 : 0),
                    1
                );
            } else {
                $calDpo       = min((float) $porcentajeDpo, 100) / 100;
                $calAusentism = min((float) $porcentajeAusentismo, 100) / 100;
                $calMarc      = min((float) $porcentajeMalasMarcaciones, 100) / 100;
                $resultadoAsistenciaVal = round(($calDpo * 5) + ($calAusentism * 5) + ($calMarc * 5), 1);
            }
            $resultadoAsistenciaLabel = $resultadoAsistenciaVal === round($resultadoAsistenciaVal) ? (int)$resultadoAsistenciaVal.'%' : "{$resultadoAsistenciaVal}%";

            // SAC
            $valsSac       = $getMetricVals($sacPorColaboradorId, $sacPorResponsable);
            $tieneCasosSac = !empty($valsSac);
            if ($tieneCasosSac) {
                $porcentajeSac      = round(array_sum($valsSac) / count($valsSac), 1);
                $porcentajeSacLabel = "{$porcentajeSac}%";
            } else {
                $porcentajeSac      = 100.0;
                $porcentajeSacLabel = '100%';
            }

            // Resultado Reparto (35 pts)
            // Rechazos — 3 niveles, igual que la fórmula de compensacion-variable-diaria:
            //   promedio < 2.0%        → 100% del peso (11 pts)
            //   2.0% ≤ promedio < 2.4% →  80% del peso (8.8 pts)
            //   promedio ≥ 2.4%        →   0% (0 pts)
            // Comparado sin redondear contra el promedio real del mes.
            $factorRechazos = 0.0;
            if ($porcentajeRechazosRaw !== null) {
                if ($porcentajeRechazosRaw < 2.0) {
                    $factorRechazos = 1.0;
                } elseif ($porcentajeRechazosRaw < 2.4) {
                    $factorRechazos = 0.8;
                }
            }
            $puntosRechazos = round($factorRechazos * 11, 1);
            $calSac            = $tieneCasosSac ? 0 : 1;
            $calAdherenciaTiempo = $porcentajeAdherenciaTiempo !== null ? (int) ($porcentajeAdherenciaTiempo >= 83) : 0;
            $calRmd            = $promedioRmd                !== null ? (int) ($promedioRmd >= 4)                : 0;
            $resultadoRepartoVal   = round($puntosRechazos + ($calSac * 8) + ($calAdherenciaTiempo * 8) + ($calRmd * 8), 1);
            $resultadoRepartoLabel = "{$resultadoRepartoVal}%";

            // Resultado Flota (15 pts — solo Conductores)
            // Estructura: CL Pre (7.5%) + Inspección 5S (7.5%).
            // La 5S reemplaza al CL Post: si el colaborador estuvo programado
            // en algún vehículo del período, su cumplimiento proviene del
            // servicio Inspeccion5sCumplimientoService; si no tuvo planeación,
            // se mantiene el CL Post manual como antes.
            if ($esConductor) {
                $clPreOk  = $porcentajeChecklistPre !== null && $porcentajeChecklistPre >= 100;

                // Leer datos 5S del colaborador (calculados en batch antes del loop)
                $datos5s         = $cumplimiento5s[$colaborador->id] ?? null;
                $tiene5s         = $datos5s !== null && $datos5s['dias_evaluables'] > 0;
                $porcentaje5sVal = $tiene5s ? (float) $datos5s['porcentaje'] : null;

                if ($tiene5s) {
                    // Columna Inspección 5S viene del servicio
                    $porcentajeInspeccion5s      = $porcentaje5sVal;
                    $porcentajeInspeccion5sLabel = $datos5s['porcentaje_label'];
                    $dias5sEvaluables            = $datos5s['dias_evaluables'];
                    $dias5sCumplidos             = $datos5s['dias_cumplidos'];
                    $dias5sIncumplidos           = $datos5s['dias_incumplidos'];
                    $dias5sExcluidos             = $datos5s['dias_excluidos'];
                    // Resultado Flota: CL Pre (7.5) + proporcional 5S (7.5)
                    $resultadoFlotaVal = round(
                        ($clPreOk ? 7.5 : 0.0) + (($porcentaje5sVal / 100) * 7.5),
                        2
                    );
                } else {
                    // Sin planeación en el período: mantiene comportamiento original
                    // con CL Post manual como segundo componente del 15%.
                    $clPostOk = $porcentajeChecklistPost !== null && $porcentajeChecklistPost >= 100;
                    $porcentajeInspeccion5s      = null;
                    $porcentajeInspeccion5sLabel = 'N/A';
                    $dias5sEvaluables            = 0;
                    $dias5sCumplidos             = 0;
                    $dias5sIncumplidos           = 0;
                    $dias5sExcluidos             = $datos5s['dias_excluidos'] ?? 0;
                    $resultadoFlotaVal = ($clPreOk && $clPostOk) ? 15.0 : 0.0;
                }

                $resultadoFlotaLabel = number_format($resultadoFlotaVal, $resultadoFlotaVal == round($resultadoFlotaVal) ? 0 : 2, ',', '.').'%';
            } else {
                $porcentajeInspeccion5s      = null;
                $porcentajeInspeccion5sLabel = 'N/A';
                $dias5sEvaluables            = 0;
                $dias5sCumplidos             = 0;
                $dias5sIncumplidos           = 0;
                $dias5sExcluidos             = 0;
                $resultadoFlotaVal   = null;
                $resultadoFlotaLabel = 'N/A';
            }

            // Total
            if ($esConductor) {
                $calificacionTotalVal = round($resultadoVal + $resultadoAsistenciaVal + $resultadoRepartoVal + $resultadoFlotaVal, 1);
            } else {
                $calificacionTotalVal = round((($resultadoVal + $resultadoAsistenciaVal + $resultadoRepartoVal) / 85) * 100, 1);
            }
            $calificacionTotalLabel = "{$calificacionTotalVal}%";

            return [
                'id'                           => $colaborador->id,
                'cedula'                       => $colaborador->cedula,
                'nombre_completo'              => $colaborador->nombre_completo,
                'nombres'                      => $colaborador->nombres,
                'apellidos'                    => $colaborador->apellidos,
                'cargo'                        => $colaborador->cargo ?? 'Sin cargo',
                'area'                         => $colaborador->area  ?? 'General',
                'foto_url'                     => $colaborador->imagen
                    ? route('gente.colaboradores.foto', $colaborador, false)
                    : null,
                'aci_realizadas'               => $aciRealizadas,
                'meta'                         => self::META_MENSUAL,
                'porcentaje'                   => $porcentaje,
                'porcentaje_owd_ruta'          => $porcentajeOwdRuta,
                'porcentaje_owd_ruta_label'    => $porcentajeOwdRutaLabel,
                'promedio_calificaciones'      => $promedioCalificacion,
                'promedio_calificaciones_label'=> $promedioCalificacionLabel,
                'resultado'                    => $resultadoVal,
                'resultado_label'              => $resultadoLabel,
                'porcentaje_pausas_activas'    => $pausasActivasOk ? 100.0 : 0.0,
                'porcentaje_pausas_activas_label' => $pausasActivasOk ? '100%' : '0%',
                'porcentaje_epp'               => $eppOk ? 100.0 : 0.0,
                'porcentaje_epp_label'         => $eppOk ? '100%' : '0%',
                'porcentaje_dpo'               => $porcentajeDpo,
                'porcentaje_dpo_label'         => $porcentajeDpoLabel,
                'porcentaje_ausentismo'        => $porcentajeAusentismo,
                'porcentaje_ausentismo_label'  => $porcentajeAusentismoLabel,
                'porcentaje_llegadas_tarde'    => $porcentajeLlegadasTarde,
                'porcentaje_llegadas_tarde_label' => $porcentajeLlegadasTardeLabel,
                'porcentaje_malas_marcaciones' => $porcentajeMalasMarcaciones,
                'porcentaje_malas_marcaciones_label' => $porcentajeMalasMarcacionesLabel,
                'resultado_asistencia'         => $resultadoAsistenciaVal,
                'resultado_asistencia_label'   => $resultadoAsistenciaLabel,
                'porcentaje_rechazos'          => $porcentajeRechazos,
                'porcentaje_rechazos_label'    => $porcentajeRechazosLabel,
                'dias_rechazos'                => !empty($valsRechazos) ? count($valsRechazos) : null,
                'porcentaje_sac'               => $porcentajeSac,
                'porcentaje_sac_label'         => $porcentajeSacLabel,
                'porcentaje_adherencia_tiempo' => $porcentajeAdherenciaTiempo,
                'porcentaje_adherencia_tiempo_label' => $porcentajeAdherenciaTiempoLabel,
                'promedio_rmd'                 => $promedioRmd,
                'promedio_rmd_label'           => $promedioRmdLabel,
                'porcentaje_checklist_pre'     => $porcentajeChecklistPre,
                'porcentaje_checklist_pre_label' => $porcentajeChecklistPreLabel,
                'promedio_checklist_pre'       => $promedioClPre,
                'porcentaje_checklist_post'    => $porcentajeChecklistPost,
                'porcentaje_checklist_post_label' => $porcentajeChecklistPostLabel,
                'promedio_checklist_post'      => $promedioClPost,
                'porcentaje_inspeccion_5s'          => $porcentajeInspeccion5s,
                'porcentaje_inspeccion_5s_label'    => $porcentajeInspeccion5sLabel,
                'dias_5s_evaluables'                => $dias5sEvaluables,
                'dias_5s_cumplidos'                 => $dias5sCumplidos,
                'dias_5s_incumplidos'               => $dias5sIncumplidos,
                'dias_5s_excluidos'                 => $dias5sExcluidos,
                'resultado_reparto'            => $resultadoRepartoVal,
                'resultado_reparto_label'      => $resultadoRepartoLabel,
                'resultado_flota'              => $resultadoFlotaVal,
                'resultado_flota_label'        => $resultadoFlotaLabel,
                'calificacion_total'           => $calificacionTotalVal,
                'calificacion_total_label'     => $calificacionTotalLabel,
                'faltantes'                    => $faltantes,
                'cumple'                       => $cumple,
                'estado'                       => $estadoStr,
            ];
        });

        return ['todosCalculados' => $todosCalculados, 'totalAcisMes' => $totalAcisMes];
    }

    public function exportar(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        set_time_limit(300);

        $mes             = $request->integer('mes')  ?: (int) now()->month;
        $anio            = $request->integer('anio') ?: (int) now()->year;
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);
        $filtroCargo     = $request->string('cargo')->trim()->toString();
        $mesesChecklistStr = $request->string('meses_checklist')->trim()->toString();
        $centro = $this->centroRequerido($request);

        // Reutiliza exactamente el mismo pipeline del index() — sin recalcular nada.
        ['todosCalculados' => $todosCalculados] =
            $this->buildFilasFinales($mes, $anio, $centro, $filtroCargo, $mesesChecklistStr);

        // Mismo orden que la vista: mayor calificación total primero
        $filas = $todosCalculados->sortByDesc('calificacion_total')->values()->all();

        if ($centro === 'UD') {
            return $this->exportarUd($filas, $mes, $anio);
        }

        // ── Construir el libro Excel ──────────────────────────────────────────
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Plan Premiación');

        $colores = [
            'seguridad' => 'D1FAE5',
            'gente'     => 'FEF3C7',
            'reparto'   => 'FFE4E6',
            'flota'     => 'DBEAFE',
            'total'     => 'EDE9FE',
            'header'    => '1E293B',
        ];

        $mN = ['','Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];
        $sheet->setCellValue('A1', "Plan Premiación — {$mN[$mes]} {$anio}");
        $sheet->mergeCells('A1:S1');
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold'=>true,'size'=>13,'color'=>['rgb'=>'FFFFFF']],
            'fill'      => ['fillType'=>'solid','startColor'=>['rgb'=>$colores['header']]],
            'alignment' => ['horizontal'=>'center'],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        // Fila 2: grupos de pilares
        $pilarCols = [
            'C'=>['C','D','E','F'], 'G'=>['G','H','I','J'],
            'K'=>['K','L','M','N','O'], 'P'=>['P','Q','R'], 'S'=>['S'],
        ];
        $grupos = [
            ['col'=>'C','label'=>'SEGURIDAD  35%','color'=>'059669'],
            ['col'=>'G','label'=>'GENTE  15%',    'color'=>'D97706'],
            ['col'=>'K','label'=>'REPARTO  35%',  'color'=>'E11D48'],
            ['col'=>'P','label'=>'FLOTA  15%',    'color'=>'2563EB'],
            ['col'=>'S','label'=>'TOTAL  100%',   'color'=>'7C3AED'],
        ];
        foreach ($grupos as $g) {
            $cols   = $pilarCols[$g['col']];
            $rango  = $g['col'].'2:'.end($cols).'2';
            $sheet->mergeCells($rango);
            $sheet->setCellValue($g['col'].'2', $g['label']);
            $sheet->getStyle($rango)->applyFromArray([
                'font'      => ['bold'=>true,'color'=>['rgb'=>'FFFFFF'],'size'=>9],
                'fill'      => ['fillType'=>'solid','startColor'=>['rgb'=>$g['color']]],
                'alignment' => ['horizontal'=>'center','vertical'=>'center'],
            ]);
        }
        $sheet->getStyle('A2:B2')->applyFromArray(['fill'=>['fillType'=>'solid','startColor'=>['rgb'=>$colores['header']]]]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        // Fila 3: sub-encabezados
        $subHeaders = [
            'A'=>'Cédula', 'B'=>'Colaborador / Cargo',
            'C'=>'% ACI (10%)', 'D'=>'% OWD Ruta (15%)', 'E'=>'% Calificaciones (10%)', 'F'=>'Resultado Seg.',
            'G'=>'% DPO (5%)', 'H'=>'% Aus. (5%)', 'I'=>'% Marc. (5%)', 'J'=>'Resultado Gente',
            'K'=>'% Rechazos (11%)', 'L'=>'% SAC (8%)', 'M'=>'% Ad. Tiempo (8%)', 'N'=>'RMD (8%)', 'O'=>'Resultado Rep.',
            'P'=>'% CL Pre (7.5%)', 'Q'=>'% CL Post (7.5%)', 'R'=>'Resultado Flota',
            'S'=>'TOTAL 100%',
        ];
        $pilarBg = [
            'C'=>$colores['seguridad'],'D'=>$colores['seguridad'],'E'=>$colores['seguridad'],'F'=>$colores['seguridad'],
            'G'=>$colores['gente'],    'H'=>$colores['gente'],    'I'=>$colores['gente'],    'J'=>$colores['gente'],
            'K'=>$colores['reparto'],  'L'=>$colores['reparto'],  'M'=>$colores['reparto'],  'N'=>$colores['reparto'],  'O'=>$colores['reparto'],
            'P'=>$colores['flota'],    'Q'=>$colores['flota'],    'R'=>$colores['flota'],
            'S'=>$colores['total'],
        ];
        foreach ($subHeaders as $col => $label) {
            $sheet->setCellValue($col.'3', $label);
            $bg = $pilarBg[$col] ?? 'E2E8F0';
            $sheet->getStyle($col.'3')->applyFromArray([
                'font'      => ['bold'=>true,'size'=>8],
                'fill'      => ['fillType'=>'solid','startColor'=>['rgb'=>$bg]],
                'alignment' => ['horizontal'=>'center','vertical'=>'center','wrapText'=>true],
                'borders'   => ['allBorders'=>['borderStyle'=>'thin','color'=>['rgb'=>'CBD5E1']]],
            ]);
        }
        $sheet->getRowDimension(3)->setRowHeight(30);

        $anchos = ['A'=>14,'B'=>30,'C'=>12,'D'=>13,'E'=>14,'F'=>12,'G'=>12,'H'=>12,'I'=>12,'J'=>14,'K'=>12,'L'=>10,'M'=>15,'N'=>10,'O'=>12,'P'=>13,'Q'=>13,'R'=>13,'S'=>12];
        foreach ($anchos as $col => $ancho) {
            $sheet->getColumnDimension($col)->setWidth($ancho);
        }

        // ── Filas de datos — escritura directa de los valores ya calculados ──
        $na  = fn ($v) => $v !== null ? $v.'%' : 'N/A';
        $fila = 4;

        foreach ($filas as $c) {
            $estadoStr = match ($c['estado']) {
                'meta_alcanzada'    => 'Meta Alcanzada',
                'en_progreso'       => 'En Progreso',
                default             => 'Sin Participación',
            };

            $datos = [
                'A' => $c['cedula'],
                'B' => $c['nombre_completo'].' - '.($c['cargo'] ?? 'Sin cargo'),
                'C' => $c['porcentaje'].'%',
                'D' => $na($c['porcentaje_owd_ruta']),
                'E' => $na($c['promedio_calificaciones']),
                'F' => $c['resultado'].'%',
                'G' => $c['porcentaje_dpo'].'%',
                'H' => $na($c['porcentaje_ausentismo']),
                'I' => $c['porcentaje_malas_marcaciones'].'%',
                'J' => $c['resultado_asistencia'].'%',
                'K' => $na($c['porcentaje_rechazos']),
                'L' => $c['porcentaje_sac'].'%',
                'M' => $na($c['porcentaje_adherencia_tiempo']),
                'N' => $c['promedio_rmd'] !== null ? (string) $c['promedio_rmd'] : 'N/A',
                'O' => $c['resultado_reparto'].'%',
                'P' => $na($c['porcentaje_checklist_pre']),
                'Q' => $na($c['porcentaje_checklist_post']),
                'R' => $c['resultado_flota'] !== null ? $c['resultado_flota'].'%' : 'N/A',
                'S' => $c['calificacion_total'].'%',
            ];

            foreach ($datos as $col => $val) {
                $sheet->setCellValue($col.$fila, $val);
                $bg    = $pilarBg[$col] ?? null;
                $style = ['borders'=>['allBorders'=>['borderStyle'=>'thin','color'=>['rgb'=>'E2E8F0']]]];
                if ($bg) $style['fill'] = ['fillType'=>'solid','startColor'=>['rgb'=>$bg]];
                $sheet->getStyle($col.$fila)->applyFromArray($style);
            }

            if ($fila % 2 === 0) {
                $sheet->getStyle('A'.$fila.':B'.$fila)->applyFromArray(['fill'=>['fillType'=>'solid','startColor'=>['rgb'=>'F8FAFC']]]);
            }

            $colorEstado = match($estadoStr) {
                'Meta Alcanzada' => '059669',
                'En Progreso'    => 'D97706',
                default          => 'E11D48',
            };
            $sheet->getStyle('S'.$fila)->getFont()->getColor()->setRGB($colorEstado);
            $sheet->getStyle('S'.$fila)->getFont()->setBold(true);
            $sheet->getRowDimension($fila)->setRowHeight(16);
            $fila++;
        }

        $sheet->freezePane('C4');
        $sheet->setAutoFilter('A3:S3');

        $filename = "plan_premiacion_{$anio}_{$mes}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control'       => 'max-age=0',
        ]);
    }

    /**
     * Exporta UD con sus indicadores manuales de Seguridad y Gente.
     *
     * @param array<int, array<string, mixed>> $filas
     */
    private function exportarUd(array $filas, int $mes, int $anio): StreamedResponse
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Plan Premiación');

        $colores = [
            'seguridad' => 'D1FAE5',
            'gente'     => 'FEF3C7',
            'reparto'   => 'FFE4E6',
            'flota'     => 'DBEAFE',
            'total'     => 'EDE9FE',
            'header'    => '1E293B',
        ];
        $headers = [
            'Cédula', 'Colaborador / Cargo',
            'Pausas Activas (17,5%)', 'EPP (17,5%)', 'Resultado Seg.',
            'Ausentismo (7,5%)', 'Llegadas Tarde (7,5%)', 'Resultado Gente',
            '% Rechazos (11%)', '% SAC (8%)', '% Ad. Tiempo (8%)', 'RMD (8%)', 'Resultado Rep.',
            '% CL Pre (7.5%)', '% CL Post (7.5%)', 'Resultado Flota',
            'TOTAL 100%',
        ];
        $groupStyles = [
            ['start' => 3, 'end' => 5, 'label' => 'SEGURIDAD  35%', 'color' => '059669', 'fill' => $colores['seguridad']],
            ['start' => 6, 'end' => 8, 'label' => 'GENTE  15%', 'color' => 'D97706', 'fill' => $colores['gente']],
            ['start' => 9, 'end' => 13, 'label' => 'REPARTO  35%', 'color' => 'E11D48', 'fill' => $colores['reparto']],
            ['start' => 14, 'end' => 16, 'label' => 'FLOTA  15%', 'color' => '2563EB', 'fill' => $colores['flota']],
            ['start' => 17, 'end' => 17, 'label' => 'TOTAL  100%', 'color' => '7C3AED', 'fill' => $colores['total']],
        ];

        $columnName = fn (int $index): string => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index);
        $lastColumn = $columnName(count($headers));
        $meses = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
        $sheet->setCellValue('A1', "Plan Premiación — {$meses[$mes]} {$anio}");
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $colores['header']]],
            'alignment' => ['horizontal' => 'center'],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        foreach ($groupStyles as $group) {
            $start = $columnName($group['start']);
            $end = $columnName($group['end']);
            $range = "{$start}2:{$end}2";
            if ($group['start'] !== $group['end']) {
                $sheet->mergeCells($range);
            }
            $sheet->setCellValue("{$start}2", $group['label']);
            $sheet->getStyle($range)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $group['color']]],
                'alignment' => ['horizontal' => 'center', 'vertical' => 'center'],
            ]);
        }
        $sheet->getStyle('A2:B2')->applyFromArray([
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $colores['header']]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        $widths = [14, 30, 20, 14, 14, 16, 18, 14, 12, 10, 15, 10, 12, 13, 13, 13, 12];
        $pillarFills = array_merge(
            array_fill(0, 2, 'E2E8F0'),
            array_fill(2, 3, $colores['seguridad']),
            array_fill(5, 3, $colores['gente']),
            array_fill(8, 5, $colores['reparto']),
            array_fill(13, 3, $colores['flota']),
            [$colores['total']]
        );
        foreach ($headers as $index => $label) {
            $column = $columnName($index + 1);
            $fill = $pillarFills[$index] ?? 'E2E8F0';
            $sheet->setCellValue("{$column}3", $label);
            $sheet->getStyle("{$column}3")->applyFromArray([
                'font' => ['bold' => true, 'size' => 8],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $fill]],
                'alignment' => ['horizontal' => 'center', 'vertical' => 'center', 'wrapText' => true],
                'borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'CBD5E1']]],
            ]);
            $sheet->getColumnDimension($column)->setWidth($widths[$index]);
        }
        $sheet->getRowDimension(3)->setRowHeight(30);

        $na = fn ($value) => $value !== null ? $value.'%' : 'N/A';
        foreach ($filas as $index => $colaborador) {
            $row = $index + 4;
            $datos = [
                $colaborador['cedula'],
                $colaborador['nombre_completo'].' - '.($colaborador['cargo'] ?? 'Sin cargo'),
                $colaborador['porcentaje_pausas_activas_label'],
                $colaborador['porcentaje_epp_label'],
                $colaborador['resultado_label'],
                $na($colaborador['porcentaje_ausentismo']),
                $colaborador['porcentaje_llegadas_tarde_label'],
                $colaborador['resultado_asistencia'].'%',
                $na($colaborador['porcentaje_rechazos']),
                $colaborador['porcentaje_sac'].'%',
                $na($colaborador['porcentaje_adherencia_tiempo']),
                $colaborador['promedio_rmd'] !== null ? (string) $colaborador['promedio_rmd'] : 'N/A',
                $colaborador['resultado_reparto'].'%',
                $na($colaborador['porcentaje_checklist_pre']),
                $na($colaborador['porcentaje_checklist_post']),
                $colaborador['resultado_flota'] !== null ? $colaborador['resultado_flota'].'%' : 'N/A',
                $colaborador['calificacion_total'].'%',
            ];

            foreach ($datos as $indexCol => $value) {
                $column = $columnName($indexCol + 1);
                $style = ['borders' => ['allBorders' => ['borderStyle' => 'thin', 'color' => ['rgb' => 'E2E8F0']]]];
                if ($indexCol >= 2) {
                    $style['fill'] = ['fillType' => 'solid', 'startColor' => ['rgb' => $pillarFills[$indexCol]]];
                }
                $sheet->setCellValue("{$column}{$row}", $value);
                $sheet->getStyle("{$column}{$row}")->applyFromArray($style);
            }
            if ($row % 2 === 0) {
                $sheet->getStyle("A{$row}:B{$row}")->applyFromArray([
                    'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'F8FAFC']],
                ]);
            }
            $sheet->getStyle("{$lastColumn}{$row}")->getFont()->getColor()->setRGB(
                match ($colaborador['estado']) {
                    'meta_alcanzada' => '059669',
                    'en_progreso' => 'D97706',
                    default => 'E11D48',
                }
            );
            $sheet->getStyle("{$lastColumn}{$row}")->getFont()->setBold(true);
            $sheet->getRowDimension($row)->setRowHeight(16);
        }

        $sheet->freezePane('C4');
        $sheet->setAutoFilter("A3:{$lastColumn}3");
        $filename = "plan_premiacion_{$anio}_{$mes}.xlsx";

        return response()->streamDownload(function () use ($spreadsheet) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Reutiliza el cálculo administrativo para el portal del colaborador.
     *
     * @return array<string, mixed>|null
     */
    public function resultadosParaPortal(Request $request, Colaborador $colaborador): ?array
    {
        $mes = $request->integer('mes') ?: (int) now()->month;
        $anio = $request->integer('anio') ?: (int) now()->year;
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);

        if (mb_strtoupper(trim((string) $colaborador->area), 'UTF-8') !== 'OPERATIVA') {
            return null;
        }

        $centro = strtoupper(trim((string) $colaborador->centro));
        if (! in_array($centro, ['UC', 'UD'], true)) {
            if ($centro !== '') {
                return null;
            }

            $perteneceUc = $this->colaboradorPerteneceCentro($colaborador, $mes, $anio, 'UC');
            $perteneceUd = $this->colaboradorPerteneceCentro($colaborador, $mes, $anio, 'UD');
            if ($perteneceUc === $perteneceUd) {
                return null;
            }

            $centro = $perteneceUc ? 'UC' : 'UD';
        }

        $request->merge(['mes' => $mes, 'anio' => $anio, 'centro' => $centro]);
        $datos = $this->datosColaborador($request, $colaborador);

        $esConductor = str_contains(mb_strtoupper((string) $colaborador->cargo, 'UTF-8'), 'CONDUCTOR');
        foreach (['cl_pre', 'cl_post'] as $checklist) {
            $datos['metricas'][$checklist]['aplica'] = $esConductor;
        }

        foreach (['aci', 'dpo', 'ausentismo', 'llegadas_tarde', 'marcaciones', 'sac'] as $metrica) {
            if (isset($datos['metricas'][$metrica])) {
                $datos['metricas'][$metrica]['meta_desc'] = '';
            }
        }

        if ($centro === 'UD') {
            $datos['historial_aci'] = [];
        }

        $datos['disponible'] = true;

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    private function datosColaborador(Request $request, Colaborador $colaborador): array
    {
        $mes  = $request->integer('mes')  ?: (int) now()->month;
        $anio = $request->integer('anio') ?: (int) now()->year;
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);
        $centro = $this->centroRequerido($request);
        $monthExpr = $this->monthExpression();

        if (! $this->colaboradorPerteneceCentro($colaborador, $mes, $anio, $centro)) {
            abort(404);
        }

        // ── ACIs del mes ─────────────────────────────────────────────────────
        $aciQuery = Aci::whereMonth('fecha_incidente', $mes)
            ->whereYear('fecha_incidente', $anio);
        $this->limitarFechasHastaHoy($aciQuery, 'fecha_incidente', $anio, [$mes]);
        $aciRealizadas = $aciQuery
            ->where('colaborador_id', $colaborador->id)
            ->count();

        $porcentajeAci = min(100.0, round(($aciRealizadas / self::META_MENSUAL) * 100, 1));

        // ── Historial ACI últimos 6 meses ──────────────────────────────────
        $historialAci = [];
        for ($i = 5; $i >= 0; $i--) {
            $fecha  = Carbon::create($anio, $mes, 1)->subMonths($i);
            $historialQuery = Aci::whereMonth('fecha_incidente', $fecha->month)
                ->whereYear('fecha_incidente', $fecha->year);
            $this->limitarFechasHastaHoy($historialQuery, 'fecha_incidente', $fecha->year, [$fecha->month]);
            $count  = $historialQuery
                ->where('colaborador_id', $colaborador->id)
                ->count();
            $historialAci[] = [
                'mes'    => $fecha->translatedFormat('M Y'),
                'total'  => $count,
                'pct'    => round(($count / self::META_MENSUAL) * 100, 1),
                'cumple' => $count >= self::META_MENSUAL,
            ];
        }

        // ── OWD Ruta del mes ──────────────────────────────────────────────
        $normStr = function ($txt): string {
            $str = mb_strtoupper(trim((string) $txt), 'UTF-8');
            $str = str_replace(['Á','É','Í','Ó','Ú','Ü','Ñ'], ['A','E','I','O','U','U','N'], $str);
            return preg_replace('/[^A-Z0-9]/', '', $str) ?? $str;
        };

        $preguntasRutaQuery = DB::table('evaluacion_owd_preguntas')
            ->join('evaluaciones_owd', 'evaluacion_owd_preguntas.evaluacion_owd_id', '=', 'evaluaciones_owd.id')
            ->whereMonth('evaluaciones_owd.fecha_evaluacion', $mes)
            ->whereYear('evaluaciones_owd.fecha_evaluacion', $anio);
        $this->limitarFechasHastaHoy($preguntasRutaQuery, 'evaluaciones_owd.fecha_evaluacion', $anio, [$mes]);
        $preguntasRuta = $preguntasRutaQuery
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = 'ruta'")
                  ->orWhereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = '\"ruta\"'")
                  ->orWhereRaw("LOWER(TRIM(evaluacion_owd_preguntas.actividad)) = '[\"ruta\"]'");
            })
            ->where(function ($q) use ($colaborador) {
                $q->where('evaluaciones_owd.colaborador_id', $colaborador->id)
                  ->orWhere('evaluaciones_owd.qr_safety', $colaborador->codigo_qr_skap);
            })
            ->select('evaluacion_owd_preguntas.puntuacion', 'evaluaciones_owd.fecha_evaluacion')
            ->get();

        $okCount   = $preguntasRuta->filter(fn ($p) => str_contains(strtolower((string) $p->puntuacion), 'ok') && !str_contains(strtolower((string) $p->puntuacion), 'no ok'))->count();
        $noOkCount = $preguntasRuta->filter(fn ($p) => str_contains(strtolower((string) $p->puntuacion), 'no ok'))->count();
        $totalOwd  = $okCount + $noOkCount;
        $owdRuta   = $totalOwd > 0 ? ($noOkCount > 0 ? 0.0 : 100.0) : null;

        // ── Calificaciones ────────────────────────────────────────────────
        $promedioCalif = DB::table('colaborador_calificaciones')
            ->where('identificacion', $colaborador->cedula)
            ->whereNotNull('nota_modulo')
            ->where(function ($query) use ($centro) {
                $query->whereRaw('UPPER(TRIM(centro_distribucion)) = ?', [$centro]);
                if ($centro === 'UD') {
                    $query->orWhereNull('centro_distribucion');
                }
            })
            ->whereDate('created_at', '<=', Carbon::today()->toDateString())
            ->avg('nota_modulo');
        $promedioCalif = $promedioCalif !== null ? round((float) $promedioCalif, 1) : null;

        // ── DPO Academy ───────────────────────────────────────────────────
        $estaEnDpo = DB::table('dpo_academy')
            ->where(function ($q) use ($mes, $anio, $monthExpr) {
                $q->where(function ($q2) use ($mes, $anio) {
                    $q2->where('mes', $mes)
                       ->where('anio', $anio);
                })->orWhere(function ($q2) use ($mes, $anio, $monthExpr) {
                    $q2->whereNull('mes')
                       ->whereIn($monthExpr('created_at'), [$mes])
                       ->whereYear('created_at', $anio);
                });
            })
            ->whereDate('created_at', '<=', Carbon::today()->toDateString())
            ->where(function ($query) use ($centro) {
                $query->whereRaw('UPPER(TRIM(centro)) = ?', [$centro]);
                if ($centro === 'UD') {
                    $query->orWhereNull('centro');
                }
            })
            ->get(['colaborador_id', 'qr_safety', 'nombre'])
            ->contains(function ($r) use ($colaborador, $normStr) {
                if ($r->colaborador_id && $r->colaborador_id == $colaborador->id) return true;
                if (!empty($r->qr_safety) && !empty($colaborador->codigo_qr_skap) && $normStr($r->qr_safety) === $normStr($colaborador->codigo_qr_skap)) return true;
                if (!empty($r->nombre) && !empty($colaborador->nombre_completo) && $normStr($r->nombre) === $normStr($colaborador->nombre_completo)) return true;
                return false;
            });

        // ── Eventos Tripulación ───────────────────────────────────────────
        // Se traen TODOS los registros del mes para poder calcular el promedio
        $hayPlaneacionesCentro = DB::table('modulaciones')
            ->where('centro', $centro)
            ->whereIn($monthExpr('fecha'), [$mes])
            ->whereYear('fecha', $anio)
            ->exists();
        $eventosColaboradorQuery = DB::table('eventos_tripulacion')
            ->whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio)
            ->when(
                $hayPlaneacionesCentro,
                fn ($query) => $query->whereExists(function ($subquery) use ($centro) {
                    $subquery->select(DB::raw(1))
                        ->from('modulaciones')
                        ->whereColumn('modulaciones.fecha', 'eventos_tripulacion.fecha')
                        ->where('modulaciones.centro', $centro);
                })
            );
        $this->limitarFechasHastaHoy($eventosColaboradorQuery, 'fecha', $anio, [$mes]);
        $eventosColaborador = $eventosColaboradorQuery
            ->get(['documento', 'nombre', 'rechazos', 'adherencia_tiempo', 'rmd', 'adherencia_checklist_pre', 'adherencia_checklist_post'])
            ->filter(function ($r) use ($colaborador, $normStr) {
                if (!empty($r->documento) && !empty($colaborador->cedula) && $normStr($r->documento) === $normStr($colaborador->cedula)) return true;
                if (!empty($r->nombre) && !empty($colaborador->nombre_completo) && $normStr($r->nombre) === $normStr($colaborador->nombre_completo)) return true;
                return false;
            });

        // Primer registro para métricas de fila única (rechazos, adherencia, rmd)
        $evento = $eventosColaborador->first();

        // Solo aplica para conductores
        $esConductor = str_contains(strtoupper((string)($colaborador->cargo ?? '')), 'CONDUCTOR');

        $manualCheck = ChecklistPlanPremiacion::where('colaborador_id', $colaborador->id)
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->first();

        $clPreAprobado  = $manualCheck ? (bool)$manualCheck->cl_pre : true;
        $clPostAprobado = $manualCheck ? (bool)$manualCheck->cl_post : true;

        // ── Ausentismo manual, con estado independiente por centro ────────
        $ausentismoAprobado = $centro === 'UD'
            ? (bool) ($manualCheck?->ausentismo_ud_ok ?? true)
            : ($manualCheck ? (bool) $manualCheck->ausentismo_ok : true);
        $porcentajeAusentismo = $ausentismoAprobado ? 100.0 : 0.0;
        $llegadasTardeAprobado = (bool) ($manualCheck?->llegadas_tarde_ok ?? true);
        $porcentajeLlegadasTarde = $llegadasTardeAprobado ? 100.0 : 0.0;

        // ── Malas Marcaciones ─────────────────────────────────────────────
        $correccionesQuery = DB::table('correcciones_marcaciones')
            ->whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio)
            ->where(function ($query) use ($centro) {
                $query->whereRaw('UPPER(TRIM(centro_costo)) = ?', [$centro]);
                if ($centro === 'UD') {
                    $query->orWhereNull('centro_costo');
                }
            });
        $this->limitarFechasHastaHoy($correccionesQuery, 'fecha', $anio, [$mes]);
        $tieneMalasMarcaciones = $correccionesQuery
            ->get(['identificacion', 'nombre_completo'])
            ->contains(function ($r) use ($colaborador, $normStr) {
                if (!empty($r->identificacion) && !empty($colaborador->cedula) && $normStr($r->identificacion) === $normStr($colaborador->cedula)) return true;
                if (!empty($r->nombre_completo) && !empty($colaborador->nombre_completo) && $normStr($r->nombre_completo) === $normStr($colaborador->nombre_completo)) return true;
                return false;
            });

        // ── SAC ───────────────────────────────────────────────────────────
        $casosSacQuery = DB::table('sac')
            ->whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio);
        $this->limitarFechasHastaHoy($casosSacQuery, 'fecha', $anio, [$mes]);
        $casosSac = $casosSacQuery
            ->where('colaborador_id', $colaborador->id)
            ->count();

        // ── Armar métricas por pilar ──────────────────────────────────────
        $metricasSeguridad = $centro === 'UD'
            ? [
                'pausas_activas' => [
                    'valor' => ($manualCheck?->pausas_activas_ok ?? false) ? 100.0 : 0.0,
                    'label' => ($manualCheck?->pausas_activas_ok ?? false) ? '100%' : '0%',
                    'pilar' => 'Seguridad', 'peso' => 17.5, 'emoji' => '🧘', 'titulo' => 'Pausas Activas',
                    'meta_desc' => 'Manual · Default 0%',
                ],
                'epp' => [
                    'valor' => ($manualCheck?->epp_ok ?? false) ? 100.0 : 0.0,
                    'label' => ($manualCheck?->epp_ok ?? false) ? '100%' : '0%',
                    'pilar' => 'Seguridad', 'peso' => 17.5, 'emoji' => '🦺', 'titulo' => 'EPP',
                    'meta_desc' => 'Manual · Default 0%',
                ],
            ]
            : [
                'aci'            => ['valor' => $porcentajeAci, 'label' => "{$porcentajeAci}%", 'pilar' => 'Seguridad', 'peso' => 10, 'emoji' => '🛡️', 'titulo' => 'ACI', 'meta_desc' => '(Realizadas ÷ 32) × 100'],
                'owd'            => ['valor' => $owdRuta, 'label' => $owdRuta !== null ? "{$owdRuta}%" : 'N/A', 'pilar' => 'Seguridad', 'peso' => 15, 'emoji' => '✅', 'titulo' => 'OWD Ruta', 'meta_desc' => 'Sin NO OK = 100% | Con NO OK = 0%'],
                'calificaciones' => ['valor' => $promedioCalif, 'label' => $promedioCalif !== null ? "{$promedioCalif}%" : 'N/A', 'pilar' => 'Seguridad', 'peso' => 10, 'emoji' => '🎓', 'titulo' => 'Calificaciones', 'meta_desc' => 'Promedio de notas por módulo'],
            ];
        $metricasGente = $centro === 'UD'
            ? [
                'ausentismo' => [
                    'valor' => $porcentajeAusentismo, 'label' => $ausentismoAprobado ? '100%' : '0%',
                    'pilar' => 'Gente', 'peso' => 7.5, 'emoji' => '📅', 'titulo' => 'Ausentismo',
                    'meta_desc' => 'Manual · Default 100%',
                ],
                'llegadas_tarde' => [
                    'valor' => $porcentajeLlegadasTarde, 'label' => $llegadasTardeAprobado ? '100%' : '0%',
                    'pilar' => 'Gente', 'peso' => 7.5, 'emoji' => '⏰', 'titulo' => 'Llegadas Tarde',
                    'meta_desc' => 'Manual · Default 100%',
                ],
            ]
            : [
                'dpo'            => ['valor' => $estaEnDpo ? 0.0 : 100.0, 'label' => $estaEnDpo ? '0%' : '100%', 'pilar' => 'Gente', 'peso' => 5, 'emoji' => '📚', 'titulo' => 'DPO Academy', 'meta_desc' => 'Sin registro = 100% | En listado = 0%'],
                'ausentismo'     => ['valor' => $porcentajeAusentismo, 'label' => $ausentismoAprobado ? '100%' : '0%', 'pilar' => 'Gente', 'peso' => 5, 'emoji' => '📅', 'titulo' => 'Ausentismo', 'meta_desc' => 'Default 100% · Manual'],
                'marcaciones'    => ['valor' => $tieneMalasMarcaciones ? 0.0 : 100.0, 'label' => $tieneMalasMarcaciones ? '0%' : '100%', 'pilar' => 'Gente', 'peso' => 5, 'emoji' => '🕐', 'titulo' => 'Malas Marcaciones', 'meta_desc' => 'Sin corrección = 100%'],
            ];
        $metricas = array_merge($metricasSeguridad, $metricasGente, [
            // REPARTO
            'rechazos'       => ['valor' => $evento?->rechazos !== null ? (float)$evento->rechazos >= 2.4 ? 0.0 : 100.0 : null, 'label' => $evento?->rechazos !== null ? ((float)$evento->rechazos >= 2.4 ? '0%' : '100%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 11, 'emoji' => '🔄', 'titulo' => 'Rechazos', 'meta_desc' => '< 2.4% rechazos = 100%'],
            'sac'            => ['valor' => $casosSac === 0 ? 100.0 : 0.0, 'label' => $casosSac === 0 ? '100%' : '0%', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '🎧', 'titulo' => 'SAC', 'meta_desc' => 'Sin casos = 100%'],
            'adherencia'     => ['valor' => $evento?->adherencia_tiempo !== null ? ((float)$evento->adherencia_tiempo >= 83 ? 100.0 : 0.0) : null, 'label' => $evento?->adherencia_tiempo !== null ? ((float)$evento->adherencia_tiempo >= 83 ? '100%' : '0%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '⏰', 'titulo' => 'Adherencia Tiempo', 'meta_desc' => '≥ 83% = 100%'],
            'rmd'            => ['valor' => $evento?->rmd !== null ? ((float)$evento->rmd >= 4 ? 100.0 : 0.0) : null, 'label' => $evento?->rmd !== null ? ((float)$evento->rmd >= 4 ? '100%' : '0%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '🏆', 'titulo' => 'RMD', 'meta_desc' => 'Promedio ≥ 4 = 100%'],
            // FLOTA — solo aplica para Conductores de Reparto
            'cl_pre'         => [
                'valor'    => $esConductor ? ($clPreAprobado ? 100.0 : 0.0) : null,
                'label'    => $esConductor ? ($clPreAprobado ? 'Aprobado' : 'No Aprobado') : 'N/A',
                'pilar'    => 'Flota', 'peso' => 7.5, 'emoji' => '🔍', 'titulo' => 'Checklist Pre',
                'meta_desc' => 'Solo conductores · Default Aprobado (100%)',
            ],
            'cl_post'        => [
                'valor'    => $esConductor ? ($clPostAprobado ? 100.0 : 0.0) : null,
                'label'    => $esConductor ? ($clPostAprobado ? 'Aprobado' : 'No Aprobado') : 'N/A',
                'pilar'    => 'Flota', 'peso' => 7.5, 'emoji' => '🏁', 'titulo' => 'Checklist Post',
                'meta_desc' => 'Solo conductores · Default Aprobado (100%)',
            ],
        ]);

        // Meses disponibles para el selector
        $mesesDisponibles = [];
        for ($i = 11; $i >= 0; $i--) {
            $f = Carbon::create($anio, $mes, 1)->subMonths($i);
            $mesesDisponibles[] = [
                'value' => (int)$f->month,
                'label' => $f->translatedFormat('F Y'),
            ];
        }

        return [
            'colaborador' => [
                'id'             => $colaborador->id,
                'nombre_completo'=> $colaborador->nombre_completo,
                'cedula'         => $colaborador->cedula,
                'cargo'          => $colaborador->cargo ?? 'Sin cargo',
                'area'           => $colaborador->area ?? 'General',
                'centro'         => $centro,
                'imagen'         => $colaborador->imagen ?? null,
                'aci_realizadas' => $aciRealizadas,
            ],
            'metricas'           => $metricas,
            'historial_aci'      => $historialAci,
            'mes'                => $mes,
            'anio'               => $anio,
            'meses_disponibles'  => $mesesDisponibles,
            'umbral_checklist'   => self::UMBRAL_CHECKLIST,
            'centro'             => $centro,
            'puede_editar'       => $request->user()?->hasAnyRole(['Administrador', 'Gente']) ?? false,
        ];
    }

    /**
     * Alterna manualmente el estado del checklist (Pre o Post) para un conductor en un mes/año.
     * POST /modules/gente/plan-premiacion/toggle-checklist
     */
    public function toggleChecklist(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'tipo'           => ['required', 'string', 'in:pre,post'],
            'centro'         => ['required', 'string', 'in:UC,UD'],
        ]);
        if ($this->periodoEsFuturo($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'No se permiten cambios en períodos futuros.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $centroSolicitado = $validated['centro'];
        $this->asegurarColaboradorDelCentro($colaborador, $validated['mes'], $validated['anio'], $centroSolicitado);

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes'            => $validated['mes'],
                'anio'           => $validated['anio'],
            ],
            [
                'cl_pre'         => true,
                'cl_post'        => true,
                'updated_by'     => $request->user()?->id,
            ]
        );

        if ($validated['tipo'] === 'pre') {
            $record->cl_pre = !$record->cl_pre;
        } else {
            $record->cl_post = !$record->cl_post;
        }

        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    /**
     * Alterna manualmente el estado del ausentismo para un colaborador en un mes/año.
     * POST /modules/gente/plan-premiacion/toggle-ausentismo
     */
    public function toggleAusentismo(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro'         => ['required', 'string', 'in:UC,UD'],
        ]);
        if ($this->periodoEsFuturo($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'No se permiten cambios en períodos futuros.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $centroSolicitado = $validated['centro'];
        $this->asegurarColaboradorDelCentro($colaborador, $validated['mes'], $validated['anio'], $centroSolicitado);

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes'            => $validated['mes'],
                'anio'           => $validated['anio'],
            ],
            [
                'cl_pre'         => true,
                'cl_post'        => true,
                'ausentismo_ok'  => true,
                'ausentismo_ud_ok' => true,
                'llegadas_tarde_ok' => true,
                'updated_by'     => $request->user()?->id,
            ]
        );

        $field = $centroSolicitado === 'UC' ? 'ausentismo_ok' : 'ausentismo_ud_ok';
        $record->{$field} = ! $record->{$field};
        $record->updated_by    = $request->user()?->id;
        $record->save();

        return back();
    }

    /**
     * Alterna manualmente Pausas Activas o EPP para un colaborador de UD.
     * POST /modules/gente/plan-premiacion/toggle-seguridad
     */
    public function toggleSeguridad(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'tipo'           => ['required', 'string', 'in:pausas_activas,epp'],
            'centro'         => ['required', 'string', 'in:UD'],
        ]);
        if ($this->periodoEsFuturo($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'No se permiten cambios en períodos futuros.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro($colaborador, $validated['mes'], $validated['anio'], 'UD');

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes'            => $validated['mes'],
                'anio'           => $validated['anio'],
            ],
            ['updated_by' => $request->user()?->id]
        );

        $field = $validated['tipo'].'_ok';
        $record->{$field} = ! $record->{$field};
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    /**
     * Alterna Llegadas Tarde de UD, iniciando en 100%.
     * POST /modules/gente/plan-premiacion/toggle-gente
     */
    public function toggleGente(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'tipo'           => ['required', 'string', 'in:llegadas_tarde'],
            'centro'         => ['required', 'string', 'in:UD'],
        ]);
        if ($this->periodoEsFuturo($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'No se permiten cambios en períodos futuros.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro($colaborador, $validated['mes'], $validated['anio'], 'UD');

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes'            => $validated['mes'],
                'anio'           => $validated['anio'],
            ],
            [
                'ausentismo_ok' => true,
                'ausentismo_ud_ok' => true,
                'llegadas_tarde_ok' => true,
                'updated_by' => $request->user()?->id,
            ]
        );

        $field = 'llegadas_tarde_ok';
        $record->{$field} = ! $record->{$field};
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    private function asegurarColaboradorDelCentro(Colaborador $colaborador, int $mes, int $anio, string $centro): void
    {
        if (! $this->colaboradorPerteneceCentro($colaborador, $mes, $anio, $centro)) {
            abort(403);
        }
    }

    private function colaboradorPerteneceCentro(Colaborador $colaborador, int $mes, int $anio, string $centro): bool
    {
        if (mb_strtoupper(trim((string) $colaborador->area), 'UTF-8') !== 'OPERATIVA') {
            return false;
        }

        $centroAsignado = strtoupper(trim((string) $colaborador->centro));
        if (in_array($centroAsignado, ['UC', 'UD'], true)) {
            return $centroAsignado === $centro;
        }
        if ($centroAsignado !== '') {
            return false;
        }

        $evidenciaCentro = $this->colaboradoresDelCentroReparto($mes, $anio, $centro);
        $evidenciaOtroCentro = $this->colaboradoresDelCentroReparto(
            $mes,
            $anio,
            $centro === 'UC' ? 'UD' : 'UC'
        );

        return $this->evidenciaIncluyeColaborador(
            $colaborador,
            array_fill_keys($evidenciaCentro['ids'], true),
            array_fill_keys($evidenciaCentro['cedulas'], true)
        ) && ! $this->evidenciaIncluyeColaborador(
            $colaborador,
            array_fill_keys($evidenciaOtroCentro['ids'], true),
            array_fill_keys($evidenciaOtroCentro['cedulas'], true)
        );
    }

    private function evidenciaIncluyeColaborador(Colaborador $colaborador, array $ids, array $cedulas): bool
    {
        $cedula = $this->normalizarDocumento($colaborador->cedula);

        return isset($ids[$colaborador->id]) || ($cedula !== '' && isset($cedulas[$cedula]));
    }
}
