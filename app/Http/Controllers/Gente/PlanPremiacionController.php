<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\Gente\PlanPremiacionGenteConfiguracion;
use App\Models\GeovictoriaAsistencia;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\Sac;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Services\Gente\ChecklistPremiacionService;
use App\Services\Gente\AusentismoPlaneacionService;
use App\Services\Flota\Inspeccion5sCumplimientoService;
use App\Support\PlanPremiacionSupport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlanPremiacionController extends Controller
{
    public const META_BASE    = 32; // Meta anual total de ACIs
    public const META_MENSUAL = 4;  // Meta mensual para calificación (÷ 4 × 100)
    private function periodoInicio(): Carbon
    {
        return Carbon::create(
            (int) config('plan-premiacion.anio_inicio'),
            (int) config('plan-premiacion.mes_inicio'),
            1,
        );
    }

    private function periodoAnteriorAlInicio(int $mes, int $anio): bool
    {
        $inicio = $this->periodoInicio();

        return Carbon::create($anio, $mes, 1)->lt($inicio);
    }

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

    private function periodoHastaHoy(int $mes, int $anio): array
    {
        if ($this->periodoAnteriorAlInicio($mes, $anio)) {
            $inicio = $this->periodoInicio();

            return [$inicio->month, $inicio->year];
        }

        $hoy = Carbon::today();

        if ($anio > $hoy->year || ($anio === $hoy->year && $mes > $hoy->month)) {
            return [$hoy->month, $hoy->year];
        }

        return [$mes, $anio];
    }

    private function modoGenteParaPeriodo(int $mes, int $anio, string $centro): string
    {
        return PlanPremiacionGenteConfiguracion::query()
            ->where('centro', $centro)
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->value('modo_gente') ?? PlanPremiacionGenteConfiguracion::MODO_ACTUAL;
    }

    private function limitarFechasHastaHoy($query, string $columna, int $anio, array $meses): void
    {
        $hoy = Carbon::today();

        if ($anio === $hoy->year && in_array($hoy->month, $meses, true)) {
            $query->whereDate($columna, '<=', $hoy->toDateString());
        }
    }

    private function identificadoresGeoVictoriaConIncidencias(array $meses, int $anio, array $identificadores): array
    {
        $identificadores = collect($identificadores)
            ->map(fn ($identificador) => trim((string) $identificador))
            ->filter()
            ->unique()
            ->values();

        if ($meses === [] || $identificadores->isEmpty()) {
            return [];
        }

        $monthExpr = PlanPremiacionSupport::monthExpression();
        $query = GeovictoriaAsistencia::query()
            ->whereIn($monthExpr('fecha'), $meses)
            ->whereIn('identificador', $identificadores)
            ->whereYear('fecha', $anio)
            ->where(fn ($incidencias) => $incidencias
                ->where('exceso_jornada', true)
                ->orWhere('descanso_no_efectivo', true));

        $this->limitarFechasHastaHoy($query, 'fecha', $anio, $meses);

        return $query->pluck('identificador')
            ->map(fn ($identificador) => PlanPremiacionSupport::normalizeKey($identificador))
            ->filter()
            ->unique()
            ->flip()
            ->all();
    }

    private function periodoNoPermitido(int $mes, int $anio): bool
    {
        $hoy = Carbon::today();

        return $this->periodoAnteriorAlInicio($mes, $anio)
            || $anio > $hoy->year
            || ($anio === $hoy->year && $mes > $hoy->month);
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
                    && ! $this->periodoAnteriorAlInicio($mesSeleccionado, $anio)
            ));
        } elseif ($anio === $this->periodoInicio()->year) {
            $meses = array_values(array_filter(
                $meses,
                fn ($mesSeleccionado) => ! $this->periodoAnteriorAlInicio($mesSeleccionado, $anio)
            ));
        }

        return $meses ?: [$mes];
    }

    /**
     * @param array{fechas_sin_entrada?: array<int, string>} $calculo
     */
    private function observacionAusentismo(
        string $centro,
        bool $esManual,
        bool $aprobado,
        ?string $observacionManual,
        array $calculo,
    ): ?string {
        if ($centro !== 'UC') {
            return null;
        }

        $observaciones = filled($observacionManual) && $esManual
            ? [trim($observacionManual)]
            : [];

        if (! $aprobado) {
            $diasFaltados = array_map(
                fn (string $fecha): string => Carbon::parse($fecha)->format('d/m'),
                $calculo['fechas_sin_entrada'] ?? [],
            );

            if ($diasFaltados !== []) {
                $observaciones[] = 'Días sin entrada: '.implode(', ', $diasFaltados);
            }
        }

        return $observaciones !== [] ? implode(' · ', $observaciones) : null;
    }

    /**
     * SAC se asigna a toda la tripulación de la modulación del período que
     * comparte el documento de transporte del caso.
     *
     * @return array<int, array<float>>
     */
    private function valoresSacPorTripulacion(Collection $colaboradores, int $mes, int $anio, string $centro): array
    {
        $sacQuery = Sac::query()
            ->where('mes', (string) $mes)
            ->where('anio', (string) $anio)
            ->whereNotNull('documento_transporte')
            ->whereRaw("TRIM(documento_transporte) <> ''");
        $hoy = Carbon::today();
        if ($anio === $hoy->year && $mes === $hoy->month) {
            $sacQuery->where(function ($query) use ($hoy) {
                $query->whereNull('fecha')
                    ->orWhereDate('fecha', '<=', $hoy->toDateString());
            });
        }

        $casos = $sacQuery->get([
            'documento_transporte',
            'cumplimiento_cierre',
            'modulacion_id',
            'modulacion_item_id',
        ]);
        if ($casos->isEmpty()) {
            return [];
        }

        $modulacionIds = $casos->pluck('modulacion_id')->filter()->unique()->values();
        $modulacionesQuery = Modulacion::query()
            ->whereIn('id', $modulacionIds)
            ->where('centro', $centro)
            ->whereIn(PlanPremiacionSupport::monthExpression()('fecha'), [$mes])
            ->whereYear('fecha', $anio);
        $this->limitarFechasHastaHoy($modulacionesQuery, 'fecha', $anio, [$mes]);
        $modulacionIds = $modulacionesQuery->pluck('id')->map(fn ($id) => (int) $id);

        if ($modulacionIds->isEmpty()) {
            return [];
        }
        $modulacionesPermitidas = array_fill_keys($modulacionIds->all(), true);

        $colaboradoresPorId = $colaboradores->keyBy('id');
        $colaboradorIdPorCedula = [];
        foreach ($colaboradores as $colaborador) {
            $cedula = PlanPremiacionSupport::normalizeKey($colaborador->cedula ?? '');
            if ($cedula !== '') {
                $colaboradorIdPorCedula[$cedula] = (int) $colaborador->id;
            }
        }

        $itemsPorId = [];
        $itemsPorModuloDocumento = [];
        $items = ModulacionItem::query()
            ->whereIn('modulacion_id', $modulacionIds)
            ->get(['id', 'modulacion_id', 'doc_tras', 'colaborador_id', 'cedula', 'tripulacion']);

        foreach ($items as $item) {
            $documento = PlanPremiacionSupport::normalizeKey($item->doc_tras ?? '');
            $itemsPorId[(int) $item->id] = $item;
            if ($documento !== '') {
                $itemsPorModuloDocumento[(int) $item->modulacion_id][$documento][] = $item;
            }
        }

        $valoresPorColaborador = [];
        foreach ($casos as $caso) {
            $modulacionId = (int) $caso->modulacion_id;
            if (! isset($modulacionesPermitidas[$modulacionId])) {
                continue;
            }

            $documento = PlanPremiacionSupport::normalizeKey($caso->documento_transporte ?? '');
            if ($documento === '') {
                continue;
            }

            $itemsDelCaso = [];
            if ($caso->modulacion_item_id !== null) {
                $item = $itemsPorId[(int) $caso->modulacion_item_id] ?? null;
                if (
                    $item
                    && (int) $item->modulacion_id === $modulacionId
                    && PlanPremiacionSupport::normalizeKey($item->doc_tras ?? '') === $documento
                ) {
                    $itemsDelCaso[] = $item;
                }
            } else {
                $itemsDelCaso = $itemsPorModuloDocumento[$modulacionId][$documento] ?? [];
            }

            $miembrosDelCaso = [];
            $agregarMiembro = function ($colaboradorId, $cedula) use (
                &$miembrosDelCaso,
                $colaboradoresPorId,
                $colaboradorIdPorCedula
            ): void {
                if ($colaboradorId !== null && isset($colaboradoresPorId[$colaboradorId])) {
                    $miembrosDelCaso[(int) $colaboradorId] = true;
                    return;
                }

                $cedulaKey = PlanPremiacionSupport::normalizeKey($cedula ?? '');
                if ($cedulaKey !== '' && isset($colaboradorIdPorCedula[$cedulaKey])) {
                    $miembrosDelCaso[$colaboradorIdPorCedula[$cedulaKey]] = true;
                }
            };

            foreach ($itemsDelCaso as $item) {
                $agregarMiembro($item->colaborador_id, $item->cedula);
                foreach (is_array($item->tripulacion) ? $item->tripulacion : [] as $miembro) {
                    if (is_array($miembro)) {
                        $agregarMiembro($miembro['colaborador_id'] ?? null, $miembro['cedula'] ?? null);
                    }
                }
            }

            $cumplimiento = mb_strtoupper(trim((string) $caso->cumplimiento_cierre), 'UTF-8');
            $valor = (
                str_contains($cumplimiento, 'TIEMPO')
                || str_contains($cumplimiento, 'SI')
                || str_contains($cumplimiento, '100')
            ) ? 100.0 : 0.0;

            foreach (array_keys($miembrosDelCaso) as $colaboradorId) {
                $valoresPorColaborador[$colaboradorId][] = $valor;
            }
        }

        return $valoresPorColaborador;
    }

    private function colaboradoresDelCentroReparto(int $mes, int $anio, string $centro): array
    {
        [$mes, $anio] = $this->periodoHastaHoy($mes, $anio);
        $ids = [];
        $cedulas = [];
        $monthExpr = PlanPremiacionSupport::monthExpression();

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
                        $cedulas[PlanPremiacionSupport::normalizeKey($item->cedula)] = true;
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
                                $cedulas[PlanPremiacionSupport::normalizeKey($miembro['cedula'])] = true;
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
                    $cedulas[PlanPremiacionSupport::normalizeKey($evento->documento)] = true;
                }
            }
        }

        return [
            'ids' => array_keys($ids),
            'cedulas' => array_keys($cedulas),
        ];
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
            'peso_componente_flota' => PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA,
            'periodo_minimo' => [
                'mes' => (int) config('plan-premiacion.mes_inicio'),
                'anio' => (int) config('plan-premiacion.anio_inicio'),
            ],
            'puede_editar' => $request->user()?->hasAnyRole(['Administrador', 'Gente']) ?? false,
            'modo_gente' => $centro === null
                ? PlanPremiacionGenteConfiguracion::MODO_ACTUAL
                : $this->modoGenteParaPeriodo($mes, $anio, $centro),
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
        $modoGente = $this->modoGenteParaPeriodo($mes, $anio, $centro);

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

        $monthExpr = PlanPremiacionSupport::monthExpression();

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
            ->where('mes', $mes)
            ->where('anio', $anio)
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

        // 5. Normalización para relacionar las fuentes del período.
        $normStr = fn ($txt) => PlanPremiacionSupport::normalizeKey($txt);

        // 6. Malas Marcaciones — GeoVictoria aplica solo si no existe captura manual.
        $malasMarcacionesIdentificacionesSet = $this->identificadoresGeoVictoriaConIncidencias(
            $mesesSeleccionados,
            $anio,
            $colaboradores->pluck('cedula')->all(),
        );

        // Use the entire selected calendar month and only values actually imported for the center.
        $eventosTripulacionQuery = DB::table('eventos_tripulacion')
            ->whereIn($monthExpr('fecha'), $mesesChecklist)
            ->whereYear('fecha', $anio)
            ->where('centro', $centro);
        $eventosTripulacionRaw = $eventosTripulacionQuery
            ->get(['fecha', 'documento', 'nombre', 'cargo', 'rechazos', 'adherencia_tiempo', 'rmd']);

        $rechazosPorDocumento = []; $rechazosPorNombre = [];
        $adherenciaTiempoPorDocumento = []; $adherenciaTiempoPorNombre = [];
        $rmdPorDocumento = []; $rmdPorNombre = [];
        $conductorPorDocumento = []; $conductorPorNombre = [];

        foreach ($eventosTripulacionRaw as $row) {
            $docKey = !empty($row->documento) ? $normStr($row->documento) : null;
            $nomKey = !empty($row->nombre)    ? $normStr($row->nombre)    : null;
            $cargoEvento = $normStr($row->cargo ?? '');
            $fechaEvento = Carbon::parse($row->fecha)->toDateString();
            if ($cargoEvento !== '' && $fechaEvento <= Carbon::today()->toDateString()) {
                if ($docKey) {
                    $conductorPorDocumento[$docKey] = ($conductorPorDocumento[$docKey] ?? false)
                        || PlanPremiacionSupport::isConductor($row->cargo ?? '');
                }
                if ($nomKey) {
                    $conductorPorNombre[$nomKey] = ($conductorPorNombre[$nomKey] ?? false)
                        || PlanPremiacionSupport::isConductor($row->cargo ?? '');
                }
            }

            if ($row->rechazos !== null) {
                $val = (float) $row->rechazos;
                if ($docKey) $rechazosPorDocumento[$docKey][$fechaEvento][] = $val;
                if ($nomKey) $rechazosPorNombre[$nomKey][$fechaEvento][]    = $val;
            }
            if ($row->adherencia_tiempo !== null) {
                $val = (float) $row->adherencia_tiempo;
                if ($docKey) $adherenciaTiempoPorDocumento[$docKey][$fechaEvento][] = $val;
                if ($nomKey) $adherenciaTiempoPorNombre[$nomKey][$fechaEvento][]    = $val;
            }
            if ($row->rmd !== null && is_numeric($row->rmd)) {
                $val = (float) $row->rmd;
                if ($docKey) $rmdPorDocumento[$docKey][$fechaEvento][] = $val;
                if ($nomKey) $rmdPorNombre[$nomKey][$fechaEvento][]    = $val;
            }
        }

        // 9. SAC — el documento se vincula con la tripulación de Modulación.
        $sacPorColaboradorId = $this->valoresSacPorTripulacion($colaboradores, $mes, $anio, $centro);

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
        $ausentismoPlaneacion = $centro === 'UC'
            ? (new AusentismoPlaneacionService())->calcularPorPeriodo($colaboradores, $mes, $anio)
            : [];

        $listadoChecklists = $colaboradores->map(fn ($colaborador) => [
            'id' => $colaborador->id,
            'cedula' => $colaborador->cedula,
            'nombre_completo' => $colaborador->nombre_completo,
            'cargo' => $colaborador->cargo,
        ])->all();
        $calificacionesChecklist = (new ChecklistPremiacionService())->calcularPorPeriodo(
            $listadoChecklists,
            $mesesChecklist,
            $anio,
            $centro
        );

        // 10b. Cumplimiento Inspección 5S por colaborador (un único query batch)
        $listadoParaServicio = $colaboradores->map(fn ($c) => [
            'id'     => $c->id,
            'cedula' => $c->cedula,
            'cargo' => $c->cargo,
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
            $malasMarcacionesIdentificacionesSet,
            $ausentismoPlaneacion,
            $rechazosPorDocumento, $rechazosPorNombre,
            $adherenciaTiempoPorDocumento, $adherenciaTiempoPorNombre,
            $rmdPorDocumento, $rmdPorNombre,
            $sacPorColaboradorId,
            $checklistsManuales, $calificacionesChecklist, $normStr, $centro, $cumplimiento5s,
            $conductorPorDocumento, $conductorPorNombre, $modoGente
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

            // Indicadores manuales de Gente
            $manualCheck            = $checklistsManuales->get($colaborador->id);
            $modoManualGente        = $modoGente === PlanPremiacionGenteConfiguracion::MODO_MANUAL;
            $modoAutomaticoGente    = $modoGente === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO;
            $dpoOk                  = $modoAutomaticoGente || (bool) ($manualCheck?->dpo_ok ?? true);
            $porcentajeDpo          = $dpoOk ? 100.0 : 0.0;
            $porcentajeDpoLabel     = $dpoOk ? '100%' : '0%';
            $manualAusentismo       = $manualCheck;
            $ausentismoUcManual     = $modoManualGente
                || (! $modoAutomaticoGente && (bool) ($manualAusentismo?->ausentismo_manualizado ?? false));
            $ausentismoCalculadoUc  = (bool) ($ausentismoPlaneacion[$colaborador->id]['calculado_ok'] ?? true);
            $ausentismoAprobadoUc   = $modoAutomaticoGente
                ? $ausentismoCalculadoUc
                : ($modoManualGente
                    ? ((bool) ($manualAusentismo?->ausentismo_manualizado ?? false)
                        ? (bool) $manualAusentismo->ausentismo_ok
                        : true)
                    : ($ausentismoUcManual
                        ? (bool) $manualAusentismo->ausentismo_ok
                        : $ausentismoCalculadoUc));
            $ausentismoAprobadoUd   = $modoAutomaticoGente
                ? true
                : (bool) ($manualAusentismo?->ausentismo_ud_ok ?? true);
            $llegadasTardeAprobado  = $modoAutomaticoGente
                ? true
                : (bool) ($manualAusentismo?->llegadas_tarde_ok ?? true);
            $ausentismoAprobado     = $centro === 'UD' ? $ausentismoAprobadoUd : $ausentismoAprobadoUc;
            $porcentajeAusentismo   = $ausentismoAprobado ? 100.0 : 0.0;
            $porcentajeAusentismoLabel = $ausentismoAprobado ? '100%' : '0%';
            $ausentismoObservacion = $this->observacionAusentismo(
                $centro,
                $ausentismoUcManual,
                $ausentismoAprobadoUc,
                $manualAusentismo?->ausentismo_observacion,
                $ausentismoPlaneacion[$colaborador->id] ?? [],
            );
            $porcentajeLlegadasTarde = $llegadasTardeAprobado ? 100.0 : 0.0;
            $porcentajeLlegadasTardeLabel = $llegadasTardeAprobado ? '100%' : '0%';

            $malasMarcacionesManual = $modoAutomaticoGente
                ? null
                : ($modoManualGente
                    ? (bool) ($manualCheck?->malas_marcaciones_ok ?? true)
                    : $manualCheck?->malas_marcaciones_ok);
            $tieneIncidenciaGeoVictoria = !empty($colaborador->cedula)
                && isset($malasMarcacionesIdentificacionesSet[$normStr($colaborador->cedula)]);
            $malasMarcacionesOk = $malasMarcacionesManual !== null
                ? (bool) $malasMarcacionesManual
                : ! $tieneIncidenciaGeoVictoria;
            $porcentajeMalasMarcaciones = $malasMarcacionesOk ? 100.0 : 0.0;
            $porcentajeMalasMarcacionesLabel = $malasMarcacionesOk ? '100%' : '0%';

            // Helper de coincidencia
            $getDailyMetricStats = function ($docMap, $nomMap) use ($colaborador, $normStr): array {
                $dailyValues = !empty($colaborador->cedula) ? ($docMap[$normStr($colaborador->cedula)] ?? null) : null;
                if ($dailyValues === null && !empty($colaborador->codigo_qr_skap)) {
                    $dailyValues = $docMap[$normStr($colaborador->codigo_qr_skap)] ?? null;
                }
                if ($dailyValues === null && !empty($colaborador->nombre_completo)) {
                    $dailyValues = $nomMap[$normStr($colaborador->nombre_completo)] ?? null;
                }

                if ($dailyValues === null) {
                    return ['promedio' => null, 'dias' => 0];
                }

                $suma = 0.0;
                $diasConDatos = 0;
                foreach ($dailyValues as $valoresDia) {
                    if ($valoresDia === []) {
                        continue;
                    }

                    $suma += array_sum($valoresDia);
                    $diasConDatos++;
                }

                return [
                    'promedio' => $diasConDatos > 0 ? $suma / $diasConDatos : null,
                    'dias' => $diasConDatos,
                ];
            };

            // Rechazos
            // Divide la suma de valores cargados entre las fechas distintas con datos.
            // Se compara SIN redondear contra la meta 2.4% para no voltear
            // casos límite (ej: 2.44 no debe redondearse a 2.4).
            $statsRechazos = $getDailyMetricStats($rechazosPorDocumento, $rechazosPorNombre);
            if ($statsRechazos['promedio'] !== null) {
                $promedioRechazosRaw   = $statsRechazos['promedio'];
                $porcentajeRechazos    = round($promedioRechazosRaw, 2);
                $porcentajeRechazosRaw = $promedioRechazosRaw;
                $porcentajeRechazosLabel = "{$porcentajeRechazos}%";
            } else {
                $porcentajeRechazos      = null;
                $porcentajeRechazosRaw   = null;
                $porcentajeRechazosLabel = 'N/A';
            }

            // Adherencia Tiempo
            $statsAdherenciaTiempo = $getDailyMetricStats($adherenciaTiempoPorDocumento, $adherenciaTiempoPorNombre);
            if ($statsAdherenciaTiempo['promedio'] !== null) {
                $porcentajeAdherenciaTiempo      = round($statsAdherenciaTiempo['promedio'], 1);
                $porcentajeAdherenciaTiempoLabel = "{$porcentajeAdherenciaTiempo}%";
            } else {
                $porcentajeAdherenciaTiempo      = null;
                $porcentajeAdherenciaTiempoLabel = 'N/A';
            }

            // RMD
            $statsRmd = $getDailyMetricStats($rmdPorDocumento, $rmdPorNombre);
            if ($statsRmd['promedio'] !== null) {
                $promedioRmd      = round($statsRmd['promedio'], 1);
                $promedioRmdLabel = "{$promedioRmd}";
            } else {
                $promedioRmd      = null;
                $promedioRmdLabel = 'N/A';
            }

            // Flota eligibility comes from the cargo imported for the evaluation period.
            $cargoDocKey = $normStr($colaborador->cedula ?? '');
            $cargoNombreKey = $normStr($colaborador->nombre_completo ?? '');
            $esConductorEvento = ($cargoDocKey !== '' && ($conductorPorDocumento[$cargoDocKey] ?? false))
                || ($cargoNombreKey !== '' && ($conductorPorNombre[$cargoNombreKey] ?? false));

            $manualCheck = $checklistsManuales->get($colaborador->id);
            $checklistPre = $calificacionesChecklist[$colaborador->id]['pre'] ?? null;
            $checklistPost = $calificacionesChecklist[$colaborador->id]['post'] ?? null;
            $datos5s = $cumplimiento5s[$colaborador->id] ?? null;
            $esConductor = $esConductorEvento
                || ($checklistPre['dias_evaluables'] ?? 0) > 0
                || ($checklistPost['dias_evaluables'] ?? 0) > 0
                || ($datos5s['dias_evaluables'] ?? 0) > 0;
            $novedadesEsManual = $manualCheck?->novedades_ok !== null;
            $porcentajeNovedades = $esConductor
                ? (($manualCheck?->novedades_ok ?? true) ? 100.0 : 0.0)
                : ($manualCheck?->novedades_ok === null
                    ? null
                    : ($manualCheck->novedades_ok ? 100.0 : 0.0));
            $pesoNovedades = $esConductor
                ? PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA
                : ($porcentajeNovedades !== null ? 15.0 : null);
            $puntosNovedades = $porcentajeNovedades !== null
                ? round(($porcentajeNovedades / 100) * $pesoNovedades, 2)
                : null;
            if ($esConductor) {
                $porcentajeChecklistPre = $checklistPre['porcentaje'] ?? null;
                $porcentajeChecklistPreLabel = $checklistPre['porcentaje_label'] ?? 'Sin días';
                $porcentajeChecklistPost = $checklistPost['porcentaje'] ?? null;
                $porcentajeChecklistPostLabel = $checklistPost['porcentaje_label'] ?? 'Sin días';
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
            $valsSac       = $sacPorColaboradorId[$colaborador->id] ?? [];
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

            // Resultado Flota: Novedades, CL Pre, CL Post y 5S suman 15 pts.
            if ($esConductor) {
                $puntosChecklistPre = (float) ($checklistPre['puntos_ponderados'] ?? 0.0);
                $puntosChecklistPost = (float) ($checklistPost['puntos_ponderados'] ?? 0.0);

                $tiene5s         = $datos5s !== null && $datos5s['dias_evaluables'] > 0;
                $porcentaje5sVal = $tiene5s ? (float) $datos5s['porcentaje'] : null;

                if ($tiene5s) {
                    $porcentajeInspeccion5s      = $porcentaje5sVal;
                    $porcentajeInspeccion5sLabel = $datos5s['porcentaje_label'];
                    $dias5sEvaluables            = $datos5s['dias_evaluables'];
                    $dias5sCumplidos             = $datos5s['dias_cumplidos'];
                    $dias5sIncumplidos           = $datos5s['dias_incumplidos'];
                    $dias5sExcluidos             = $datos5s['dias_excluidos'];
                    $puntosInspeccion5s = round(
                        ($porcentaje5sVal / 100) * PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA,
                        2
                    );
                } else {
                    $porcentajeInspeccion5s      = null;
                    $porcentajeInspeccion5sLabel = 'N/A';
                    $dias5sEvaluables            = 0;
                    $dias5sCumplidos             = 0;
                    $dias5sIncumplidos           = 0;
                    $dias5sExcluidos             = $datos5s['dias_excluidos'] ?? 0;
                    $puntosInspeccion5s = null;
                }

                $resultadoFlotaVal = round(
                    $puntosNovedades
                        + $puntosChecklistPre
                        + $puntosChecklistPost
                        + ($puntosInspeccion5s ?? 0.0),
                    2
                );
                $resultadoFlotaLabel = number_format($resultadoFlotaVal, $resultadoFlotaVal == round($resultadoFlotaVal) ? 0 : 2, ',', '.').'%';
            } else {
                $porcentajeInspeccion5s      = null;
                $porcentajeInspeccion5sLabel = 'N/A';
                $dias5sEvaluables            = 0;
                $dias5sCumplidos             = 0;
                $dias5sIncumplidos           = 0;
                $dias5sExcluidos             = 0;
                $puntosInspeccion5s = null;
                $resultadoFlotaVal = $puntosNovedades;
                $resultadoFlotaLabel = $resultadoFlotaVal === null
                    ? 'N/A'
                    : number_format($resultadoFlotaVal, $resultadoFlotaVal == round($resultadoFlotaVal) ? 0 : 2, ',', '.').'%';
            }

            // Total
            if ($esConductor) {
                $calificacionTotalVal = round($resultadoVal + $resultadoAsistenciaVal + $resultadoRepartoVal + $resultadoFlotaVal, 1);
            } elseif ($resultadoFlotaVal !== null) {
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
                'dpo_observacion'               => $modoAutomaticoGente ? null : $manualCheck?->dpo_observacion,
                'porcentaje_ausentismo'        => $porcentajeAusentismo,
                'porcentaje_ausentismo_label'  => $porcentajeAusentismoLabel,
                'ausentismo_es_manual' => $centro === 'UC' && $ausentismoUcManual,
                'ausentismo_observacion' => $ausentismoObservacion,
                'ausentismo_observacion_manual' => $centro === 'UC' && $ausentismoUcManual
                    ? $manualAusentismo?->ausentismo_observacion
                    : null,
                'porcentaje_llegadas_tarde'    => $porcentajeLlegadasTarde,
                'porcentaje_llegadas_tarde_label' => $porcentajeLlegadasTardeLabel,
                'porcentaje_malas_marcaciones' => $porcentajeMalasMarcaciones,
                'porcentaje_malas_marcaciones_label' => $porcentajeMalasMarcacionesLabel,
                'malas_marcaciones_manual' => $malasMarcacionesManual,
                'malas_marcaciones_observacion' => $modoAutomaticoGente ? null : $manualCheck?->malas_marcaciones_observacion,
                'malas_marcaciones_tiene_incidencia' => $tieneIncidenciaGeoVictoria,
                'resultado_asistencia'         => $resultadoAsistenciaVal,
                'resultado_asistencia_label'   => $resultadoAsistenciaLabel,
                'porcentaje_rechazos'          => $porcentajeRechazos,
                'porcentaje_rechazos_label'    => $porcentajeRechazosLabel,
                'dias_rechazos'                => $statsRechazos['dias'] > 0 ? $statsRechazos['dias'] : null,
                'porcentaje_sac'               => $porcentajeSac,
                'porcentaje_sac_label'         => $porcentajeSacLabel,
                'porcentaje_adherencia_tiempo' => $porcentajeAdherenciaTiempo,
                'porcentaje_adherencia_tiempo_label' => $porcentajeAdherenciaTiempoLabel,
                'promedio_rmd'                 => $promedioRmd,
                'promedio_rmd_label'           => $promedioRmdLabel,
                'porcentaje_checklist_pre'     => $porcentajeChecklistPre,
                'porcentaje_checklist_pre_label' => $porcentajeChecklistPreLabel,
                'promedio_checklist_pre'       => $promedioClPre,
                'dias_checklist_pre_evaluables' => $esConductor ? ($checklistPre['dias_evaluables'] ?? 0) : null,
                'dias_checklist_pre_cumplidos' => $esConductor ? ($checklistPre['dias_cumplidos'] ?? 0) : null,
                'puntos_checklist_pre' => $esConductor ? ($checklistPre['puntos_ponderados'] ?? 0.0) : null,
                'porcentaje_checklist_post'    => $porcentajeChecklistPost,
                'porcentaje_checklist_post_label' => $porcentajeChecklistPostLabel,
                'promedio_checklist_post'      => $promedioClPost,
                'dias_checklist_post_evaluables' => $esConductor ? ($checklistPost['dias_evaluables'] ?? 0) : null,
                'dias_checklist_post_cumplidos' => $esConductor ? ($checklistPost['dias_cumplidos'] ?? 0) : null,
                'puntos_checklist_post' => $esConductor ? ($checklistPost['puntos_ponderados'] ?? 0.0) : null,
                'porcentaje_novedades'         => $porcentajeNovedades,
                'novedades_es_manual'          => $novedadesEsManual,
                'novedades_observacion'        => $novedadesEsManual ? $manualCheck?->novedades_observacion : null,
                'puntos_novedades' => $puntosNovedades,
                'peso_novedades' => $pesoNovedades,
                'porcentaje_inspeccion_5s'          => $porcentajeInspeccion5s,
                'porcentaje_inspeccion_5s_label'    => $porcentajeInspeccion5sLabel,
                'puntos_inspeccion_5s' => $puntosInspeccion5s,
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
        $sheet->mergeCells('A1:T1');
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold'=>true,'size'=>13,'color'=>['rgb'=>'FFFFFF']],
            'fill'      => ['fillType'=>'solid','startColor'=>['rgb'=>$colores['header']]],
            'alignment' => ['horizontal'=>'center'],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(22);

        // Fila 2: grupos de pilares
        $pilarCols = [
            'C'=>['C','D','E','F'], 'G'=>['G','H','I','J'],
            'K'=>['K','L','M','N','O'], 'P'=>['P','Q','R','S','T'], 'U'=>['U'],
        ];
        $grupos = [
            ['col'=>'C','label'=>'SEGURIDAD  35%','color'=>'059669'],
            ['col'=>'G','label'=>'GENTE  15%',    'color'=>'D97706'],
            ['col'=>'K','label'=>'REPARTO  35%',  'color'=>'E11D48'],
            ['col'=>'P','label'=>'FLOTA  15%',    'color'=>'2563EB'],
            ['col'=>'U','label'=>'TOTAL  100%',   'color'=>'7C3AED'],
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
            'P'=>'% CL Pre (3,75 pts)', 'Q'=>'% CL Post (3,75 pts)', 'R'=>'Inspección 5S (3,75 pts)',
            'S'=>'Novedades (3,75 pts conductor / 15 pts no conductor)', 'T'=>'Resultado Flota (15 pts)',
            'U'=>'TOTAL 100%',
        ];
        $pilarBg = [
            'C'=>$colores['seguridad'],'D'=>$colores['seguridad'],'E'=>$colores['seguridad'],'F'=>$colores['seguridad'],
            'G'=>$colores['gente'],    'H'=>$colores['gente'],    'I'=>$colores['gente'],    'J'=>$colores['gente'],
            'K'=>$colores['reparto'],  'L'=>$colores['reparto'],  'M'=>$colores['reparto'],  'N'=>$colores['reparto'],  'O'=>$colores['reparto'],
            'P'=>$colores['flota'],    'Q'=>$colores['flota'],    'R'=>$colores['flota'],    'S'=>$colores['flota'], 'T'=>$colores['flota'],
            'U'=>$colores['total'],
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

        $anchos = ['A'=>14,'B'=>30,'C'=>12,'D'=>13,'E'=>14,'F'=>12,'G'=>12,'H'=>12,'I'=>12,'J'=>14,'K'=>12,'L'=>10,'M'=>15,'N'=>10,'O'=>12,'P'=>13,'Q'=>13,'R'=>15,'S'=>35,'T'=>13,'U'=>12];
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
                'R' => $na($c['porcentaje_inspeccion_5s']),
                'S' => $na($c['porcentaje_novedades']),
                'T' => $c['resultado_flota'] !== null ? $c['resultado_flota'].'%' : 'N/A',
                'U' => $c['calificacion_total'].'%',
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
            $sheet->getStyle('U'.$fila)->getFont()->getColor()->setRGB($colorEstado);
            $sheet->getStyle('U'.$fila)->getFont()->setBold(true);
            $sheet->getRowDimension($fila)->setRowHeight(16);
            $fila++;
        }

        $sheet->freezePane('C4');
        $sheet->setAutoFilter('A3:U3');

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
            '% CL Pre (3,75 pts)', '% CL Post (3,75 pts)', 'Inspección 5S (3,75 pts)',
            'Novedades (3,75 pts conductor / 15 pts no conductor)', 'Resultado Flota (15 pts)',
            'TOTAL 100%',
        ];
        $groupStyles = [
            ['start' => 3, 'end' => 5, 'label' => 'SEGURIDAD  35%', 'color' => '059669', 'fill' => $colores['seguridad']],
            ['start' => 6, 'end' => 8, 'label' => 'GENTE  15%', 'color' => 'D97706', 'fill' => $colores['gente']],
            ['start' => 9, 'end' => 13, 'label' => 'REPARTO  35%', 'color' => 'E11D48', 'fill' => $colores['reparto']],
            ['start' => 14, 'end' => 18, 'label' => 'FLOTA  15%', 'color' => '2563EB', 'fill' => $colores['flota']],
            ['start' => 19, 'end' => 19, 'label' => 'TOTAL  100%', 'color' => '7C3AED', 'fill' => $colores['total']],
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

        $widths = [14, 30, 20, 14, 14, 16, 18, 14, 12, 10, 15, 10, 12, 13, 13, 15, 35, 13, 12];
        $pillarFills = array_merge(
            array_fill(0, 2, 'E2E8F0'),
            array_fill(2, 3, $colores['seguridad']),
            array_fill(5, 3, $colores['gente']),
            array_fill(8, 5, $colores['reparto']),
            array_fill(13, 5, $colores['flota']),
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
                $na($colaborador['porcentaje_inspeccion_5s']),
                $na($colaborador['porcentaje_novedades']),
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
        $modoGente = $this->modoGenteParaPeriodo($mes, $anio, $centro);
        $modoManualGente = $modoGente === PlanPremiacionGenteConfiguracion::MODO_MANUAL;
        $modoAutomaticoGente = $modoGente === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO;
        $monthExpr = PlanPremiacionSupport::monthExpression();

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
        $fechaFinHistorial = Carbon::create($anio, $mes, 1);
        $fechaInicioHistorial = $fechaFinHistorial->copy()->subMonths(5);
        $fechaMinima = $this->periodoInicio();
        if ($fechaInicioHistorial->lt($fechaMinima)) {
            $fechaInicioHistorial = $fechaMinima;
        }

        for ($fecha = $fechaInicioHistorial; $fecha->lte($fechaFinHistorial); $fecha->addMonth()) {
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
        $normStr = fn ($txt) => PlanPremiacionSupport::normalizeKey($txt);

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
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->where(function ($query) use ($centro) {
                $query->whereRaw('UPPER(TRIM(centro_distribucion)) = ?', [$centro]);
                if ($centro === 'UD') {
                    $query->orWhereNull('centro_distribucion');
                }
            })
            ->whereDate('created_at', '<=', Carbon::today()->toDateString())
            ->avg('nota_modulo');
        $promedioCalif = $promedioCalif !== null ? round((float) $promedioCalif, 1) : null;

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
            ->get(['documento', 'nombre', 'rechazos', 'adherencia_tiempo', 'rmd'])
            ->filter(function ($r) use ($colaborador, $normStr) {
                if (!empty($r->documento) && !empty($colaborador->cedula) && $normStr($r->documento) === $normStr($colaborador->cedula)) return true;
                if (!empty($r->nombre) && !empty($colaborador->nombre_completo) && $normStr($r->nombre) === $normStr($colaborador->nombre_completo)) return true;
                return false;
            });

        // Primer registro para métricas de fila única (rechazos, adherencia, rmd)
        $evento = $eventosColaborador->first();

        // Solo aplica para conductores
        $esConductorEvento = $this->esConductorEnPeriodo($colaborador, $mes, $anio, $centro);

        $manualCheck = ChecklistPlanPremiacion::where('colaborador_id', $colaborador->id)
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->first();

        $checklistCalculado = (new ChecklistPremiacionService())->calcularPorPeriodo(
            [[
                'id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
                'nombre_completo' => $colaborador->nombre_completo,
                'cargo' => $colaborador->cargo,
            ]],
            [$mes],
            $anio,
            $centro
        )[$colaborador->id] ?? null;
        $checklistPre = $checklistCalculado['pre'] ?? null;
        $checklistPost = $checklistCalculado['post'] ?? null;
        $datos5s = (new Inspeccion5sCumplimientoService())->calcularPorPeriodo(
            [['id' => $colaborador->id, 'cedula' => $colaborador->cedula, 'cargo' => $colaborador->cargo]],
            $mes,
            $anio,
            $centro
        )[$colaborador->id] ?? null;
        $esConductor = $esConductorEvento
            || ($checklistPre['dias_evaluables'] ?? 0) > 0
            || ($checklistPost['dias_evaluables'] ?? 0) > 0
            || ($datos5s['dias_evaluables'] ?? 0) > 0;
        $porcentaje5s = $datos5s !== null && $datos5s['dias_evaluables'] > 0
            ? (float) $datos5s['porcentaje']
            : null;
        $puntos5s = $porcentaje5s !== null
            ? round(($porcentaje5s / 100) * PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA, 2)
            : null;
        $novedadesEsManual = $manualCheck?->novedades_ok !== null;
        $porcentajeNovedades = $esConductor
            ? (($manualCheck?->novedades_ok ?? true) ? 100.0 : 0.0)
            : ($manualCheck?->novedades_ok === null
                ? null
                : ($manualCheck->novedades_ok ? 100.0 : 0.0));
        $pesoNovedades = $esConductor
            ? PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA
            : ($porcentajeNovedades !== null ? 15.0 : null);
        $puntosNovedades = $porcentajeNovedades !== null
            ? round(($porcentajeNovedades / 100) * $pesoNovedades, 2)
            : null;

        $dpoOk = $modoAutomaticoGente || (bool) ($manualCheck?->dpo_ok ?? true);
        $porcentajeDpo = $dpoOk ? 100.0 : 0.0;
        $porcentajeDpoLabel = $dpoOk ? '100%' : '0%';

        // ── Ausentismo UC usa Planeación + GeoVictoria si no hay captura manual;
        // UD conserva el estado que ya se gestiona desde Planeación.
        $ausentismoUcManual = $modoManualGente
            || (! $modoAutomaticoGente && (bool) ($manualCheck?->ausentismo_manualizado ?? false));
        $ausentismoPlaneacion = $centro === 'UC'
            ? (new AusentismoPlaneacionService())->calcularPorPeriodo(collect([$colaborador]), $mes, $anio)
            : [];
        $ausentismoCalculadoUc = (bool) ($ausentismoPlaneacion[$colaborador->id]['calculado_ok'] ?? true);
        $ausentismoAprobado = $centro === 'UD'
            ? ($modoAutomaticoGente ? true : (bool) ($manualCheck?->ausentismo_ud_ok ?? true))
            : ($modoAutomaticoGente
                ? $ausentismoCalculadoUc
                : ($modoManualGente
                    ? ((bool) ($manualCheck?->ausentismo_manualizado ?? false)
                        ? (bool) $manualCheck->ausentismo_ok
                        : true)
                    : ($ausentismoUcManual
                        ? (bool) $manualCheck->ausentismo_ok
                        : $ausentismoCalculadoUc)));
        $porcentajeAusentismo = $ausentismoAprobado ? 100.0 : 0.0;
        $ausentismoObservacion = $this->observacionAusentismo(
            $centro,
            $ausentismoUcManual,
            $ausentismoAprobado,
            $manualCheck?->ausentismo_observacion,
            $ausentismoPlaneacion[$colaborador->id] ?? [],
        );
        $llegadasTardeAprobado = $modoAutomaticoGente
            ? true
            : (bool) ($manualCheck?->llegadas_tarde_ok ?? true);
        $porcentajeLlegadasTarde = $llegadasTardeAprobado ? 100.0 : 0.0;

        $malasMarcacionesIdentificacionesSet = $this->identificadoresGeoVictoriaConIncidencias(
            [$mes],
            $anio,
            [$colaborador->cedula],
        );
        $malasMarcacionesManual = $modoAutomaticoGente
            ? null
            : ($modoManualGente
                ? (bool) ($manualCheck?->malas_marcaciones_ok ?? true)
                : $manualCheck?->malas_marcaciones_ok);
        $tieneIncidenciaGeoVictoria = !empty($colaborador->cedula)
            && isset($malasMarcacionesIdentificacionesSet[$normStr($colaborador->cedula)]);
        $malasMarcacionesOk = $malasMarcacionesManual !== null
            ? (bool) $malasMarcacionesManual
            : ! $tieneIncidenciaGeoVictoria;
        $porcentajeMalasMarcaciones = $malasMarcacionesOk ? 100.0 : 0.0;
        $porcentajeMalasMarcacionesLabel = $malasMarcacionesOk ? '100%' : '0%';

        // ── SAC — documento de transporte compartido por toda la tripulación ──
        $valoresSac = $this->valoresSacPorTripulacion(collect([$colaborador]), $mes, $anio, $centro);
        $casosSac = count($valoresSac[$colaborador->id] ?? []);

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
                    'meta_desc' => $modoAutomaticoGente
                        ? 'Regla actual del módulo: 100% por defecto.'
                        : 'Manual · Default 100%',
                ],
                'llegadas_tarde' => [
                    'valor' => $porcentajeLlegadasTarde, 'label' => $llegadasTardeAprobado ? '100%' : '0%',
                    'pilar' => 'Gente', 'peso' => 7.5, 'emoji' => '⏰', 'titulo' => 'Llegadas Tarde',
                    'meta_desc' => $modoAutomaticoGente
                        ? 'Regla actual del módulo: 100% por defecto.'
                        : 'Manual · Default 100%',
                ],
            ]
            : [
                'dpo'            => [
                    'valor' => $porcentajeDpo,
                    'label' => $porcentajeDpoLabel,
                    'pilar' => 'Gente', 'peso' => 5, 'emoji' => '📚', 'titulo' => 'DPO',
                    'meta_desc' => $modoAutomaticoGente
                        ? 'Regla actual del módulo: 100% por defecto.'
                        : 'Manual · Default 100%',
                ],
                'ausentismo'     => [
                    'valor' => $porcentajeAusentismo,
                    'label' => $ausentismoAprobado ? '100%' : '0%',
                    'observacion' => $ausentismoObservacion,
                    'es_manual' => $centro === 'UC' && $ausentismoUcManual,
                    'pilar' => 'Gente', 'peso' => 5, 'emoji' => '📅', 'titulo' => 'Ausentismo',
                    'meta_desc' => $centro === 'UC'
                        ? ($modoAutomaticoGente
                            ? 'Planeación + Entrada GeoVictoria.'
                            : 'Planeación + Entrada GeoVictoria; captura manual prioritaria')
                        : ($modoAutomaticoGente
                            ? 'Regla actual del módulo: 100% por defecto.'
                            : 'Manual · Default 100%'),
                ],
                'marcaciones'    => [
                    'valor' => $porcentajeMalasMarcaciones,
                    'label' => $porcentajeMalasMarcacionesLabel,
                    'observacion' => $modoAutomaticoGente ? null : $manualCheck?->malas_marcaciones_observacion,
                    'pilar' => 'Gente', 'peso' => 5, 'emoji' => '🕐', 'titulo' => 'Malas Marcaciones',
                    'meta_desc' => $modoAutomaticoGente
                        ? 'Incidencias de GeoVictoria = 0%; sin incidencias = 100%.'
                        : 'Captura manual prevalece; sin captura, incidencias de GeoVictoria = 0%',
                ],
            ];
        $metricas = array_merge($metricasSeguridad, $metricasGente, [
            // REPARTO
            'rechazos'       => ['valor' => $evento?->rechazos !== null ? (float)$evento->rechazos >= 2.4 ? 0.0 : 100.0 : null, 'label' => $evento?->rechazos !== null ? ((float)$evento->rechazos >= 2.4 ? '0%' : '100%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 11, 'emoji' => '🔄', 'titulo' => 'Rechazos', 'meta_desc' => '< 2.4% rechazos = 100%'],
            'sac'            => ['valor' => $casosSac === 0 ? 100.0 : 0.0, 'label' => $casosSac === 0 ? '100%' : '0%', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '🎧', 'titulo' => 'SAC', 'meta_desc' => 'Sin casos = 100%'],
            'adherencia'     => ['valor' => $evento?->adherencia_tiempo !== null ? ((float)$evento->adherencia_tiempo >= 83 ? 100.0 : 0.0) : null, 'label' => $evento?->adherencia_tiempo !== null ? ((float)$evento->adherencia_tiempo >= 83 ? '100%' : '0%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '⏰', 'titulo' => 'Adherencia Tiempo', 'meta_desc' => '≥ 83% = 100%'],
            'rmd'            => ['valor' => $evento?->rmd !== null ? ((float)$evento->rmd >= 4 ? 100.0 : 0.0) : null, 'label' => $evento?->rmd !== null ? ((float)$evento->rmd >= 4 ? '100%' : '0%') : 'N/A', 'pilar' => 'Reparto', 'peso' => 8, 'emoji' => '🏆', 'titulo' => 'RMD', 'meta_desc' => 'Promedio ≥ 4 = 100%'],
            // FLOTA — solo aplica para Conductores de Reparto
            'cl_pre'         => [
                'valor'    => $esConductor ? ($checklistPre['porcentaje'] ?? null) : null,
                'label'    => $esConductor ? ($checklistPre['porcentaje_label'] ?? 'Sin días') : 'N/A',
                'pilar'    => 'Flota', 'peso' => PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA, 'emoji' => '🔍', 'titulo' => 'Checklist Pre',
                'meta_desc' => 'Promedio mensual: días con CHECK realizado / días de vehículo asignados × 100.',
                'dias_evaluables' => $esConductor ? ($checklistPre['dias_evaluables'] ?? 0) : null,
                'dias_cumplidos' => $esConductor ? ($checklistPre['dias_cumplidos'] ?? 0) : null,
                'puntos_ponderados' => $esConductor ? ($checklistPre['puntos_ponderados'] ?? 0.0) : null,
            ],
            'cl_post'        => [
                'valor'    => $esConductor ? ($checklistPost['porcentaje'] ?? null) : null,
                'label'    => $esConductor ? ($checklistPost['porcentaje_label'] ?? 'Sin días') : 'N/A',
                'pilar'    => 'Flota', 'peso' => PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA, 'emoji' => '🏁', 'titulo' => 'Checklist Post',
                'meta_desc' => 'Promedio mensual: días con CHECK realizado / días de vehículo asignados × 100.',
                'dias_evaluables' => $esConductor ? ($checklistPost['dias_evaluables'] ?? 0) : null,
                'dias_cumplidos' => $esConductor ? ($checklistPost['dias_cumplidos'] ?? 0) : null,
                'puntos_ponderados' => $esConductor ? ($checklistPost['puntos_ponderados'] ?? 0.0) : null,
            ],
            'novedades' => [
                'valor' => $porcentajeNovedades,
                'label' => $porcentajeNovedades === null ? 'N/A' : "{$porcentajeNovedades}%",
                'es_manual' => $novedadesEsManual,
                'observacion' => $novedadesEsManual ? $manualCheck?->novedades_observacion : null,
                'pilar' => 'Flota', 'peso' => $pesoNovedades,
                'emoji' => '🛠️', 'titulo' => 'Novedades (Pérdidas o daños)',
                'meta_desc' => $esConductor
                    ? 'Manual · 3,75 puntos para conductores.'
                    : 'Manual · Si se asigna a un no conductor, aporta los 15 puntos de Flota.',
                'puntos_ponderados' => $puntosNovedades,
            ],
            'inspeccion_5s' => [
                'valor' => $porcentaje5s,
                'label' => ! $esConductor
                    ? 'N/A'
                    : ($porcentaje5s === null ? 'Sin días' : $datos5s['porcentaje_label']),
                'pilar' => 'Flota', 'peso' => PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA,
                'emoji' => '✅', 'titulo' => 'Inspección 5S',
                'meta_desc' => 'Solo se califican formularios 5S reales, diligenciados y guardados.',
                'dias_evaluables' => $esConductor ? ($datos5s['dias_evaluables'] ?? 0) : null,
                'dias_cumplidos' => $esConductor ? ($datos5s['dias_cumplidos'] ?? 0) : null,
                'puntos_ponderados' => $esConductor ? $puntos5s : null,
            ],
        ]);
        foreach (['cl_pre', 'cl_post', 'inspeccion_5s'] as $metricaFlota) {
            $metricas[$metricaFlota]['aplica'] = $esConductor;
        }
        $metricas['novedades']['aplica'] = $porcentajeNovedades !== null;

        // Meses disponibles para el selector
        $mesesDisponibles = [];
        $fechaFin = Carbon::create($anio, $mes, 1);
        $fechaInicio = $fechaFin->copy()->subMonths(11);
        if ($fechaInicio->lt($fechaMinima)) {
            $fechaInicio = $fechaMinima->copy();
        }
        for ($f = $fechaInicio; $f->lte($fechaFin); $f->addMonth()) {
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
            'centro'             => $centro,
            'puede_editar'       => $request->user()?->hasAnyRole(['Administrador', 'Gente']) ?? false,
        ];
    }

    public function toggleNovedades(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro'         => ['required', 'string', 'in:UC,UD'],
        ]);
        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro(
            $colaborador,
            $validated['mes'],
            $validated['anio'],
            $validated['centro']
        );

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes'            => $validated['mes'],
                'anio'           => $validated['anio'],
            ],
            [
                'cl_pre'      => true,
                'cl_post'     => true,
                'updated_by'  => $request->user()?->id,
            ]
        );
        $record->novedades_ok = $record->novedades_ok === null
            ? ! $this->esConductorEnPeriodo(
                $colaborador,
                $validated['mes'],
                $validated['anio'],
                $validated['centro']
            )
            : ! $record->novedades_ok;
        $record->novedades_observacion = null;
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    public function actualizarNovedades(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro' => ['required', 'string', 'in:UC,UD'],
            'manual' => ['required', 'boolean'],
            'novedades_ok' => ['required_if:manual,1', 'boolean'],
            'novedades_observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro(
            $colaborador,
            $validated['mes'],
            $validated['anio'],
            $validated['centro'],
        );

        $record = ChecklistPlanPremiacion::query()
            ->where('colaborador_id', $colaborador->id)
            ->where('mes', $validated['mes'])
            ->where('anio', $validated['anio'])
            ->first();

        if (! $request->boolean('manual')) {
            if ($record !== null) {
                $record->novedades_ok = null;
                $record->novedades_observacion = null;
                $record->updated_by = $request->user()?->id;
                $record->save();
            }

            return back();
        }

        $record ??= ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $colaborador->id,
                'mes' => $validated['mes'],
                'anio' => $validated['anio'],
            ],
            [
                'cl_pre' => true,
                'cl_post' => true,
                'updated_by' => $request->user()?->id,
            ],
        );
        $record->novedades_ok = $request->boolean('novedades_ok');
        $record->novedades_observacion = filled($validated['novedades_observacion'] ?? null)
            ? trim($validated['novedades_observacion'])
            : null;
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    public function actualizarDpo(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro' => ['required', 'string', 'in:UC'],
            'dpo_ok' => ['required', 'boolean'],
            'dpo_observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }
        if ($this->modoGenteParaPeriodo($validated['mes'], $validated['anio'], 'UC') === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO) {
            return back()->withErrors(['modo_gente' => 'El módulo Gente está en modo automático para este período.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro(
            $colaborador,
            $validated['mes'],
            $validated['anio'],
            'UC',
        );

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes' => $validated['mes'],
                'anio' => $validated['anio'],
            ],
            [
                'dpo_ok' => true,
                'updated_by' => $request->user()?->id,
            ],
        );
        $record->dpo_ok = $request->boolean('dpo_ok');
        $record->dpo_observacion = filled($validated['dpo_observacion'] ?? null)
            ? trim($validated['dpo_observacion'])
            : null;
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    public function actualizarMalasMarcaciones(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro' => ['required', 'string', 'in:UC'],
            'malas_marcaciones_ok' => ['required', 'boolean'],
            'malas_marcaciones_observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }
        if ($this->modoGenteParaPeriodo($validated['mes'], $validated['anio'], 'UC') === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO) {
            return back()->withErrors(['modo_gente' => 'El módulo Gente está en modo automático para este período.']);
        }

        $colaborador = Colaborador::findOrFail($validated['colaborador_id']);
        $this->asegurarColaboradorDelCentro($colaborador, $validated['mes'], $validated['anio'], 'UC');

        $record = ChecklistPlanPremiacion::firstOrCreate(
            [
                'colaborador_id' => $validated['colaborador_id'],
                'mes' => $validated['mes'],
                'anio' => $validated['anio'],
            ],
            ['updated_by' => $request->user()?->id],
        );
        $record->malas_marcaciones_ok = $request->boolean('malas_marcaciones_ok');
        $record->malas_marcaciones_observacion = filled($validated['malas_marcaciones_observacion'] ?? null)
            ? trim($validated['malas_marcaciones_observacion'])
            : null;
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    public function configurarGente(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'centro' => ['required', 'string', 'in:UC,UD'],
            'modo_gente' => ['required', 'string', 'in:actual,manual,automatico'],
        ]);

        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }

        $configuracion = PlanPremiacionGenteConfiguracion::query()
            ->where('centro', $validated['centro'])
            ->where('mes', $validated['mes'])
            ->where('anio', $validated['anio']);

        if ($validated['modo_gente'] === PlanPremiacionGenteConfiguracion::MODO_ACTUAL) {
            $configuracion->delete();
        } else {
            PlanPremiacionGenteConfiguracion::updateOrCreate(
                [
                    'centro' => $validated['centro'],
                    'mes' => $validated['mes'],
                    'anio' => $validated['anio'],
                ],
                [
                    'modo_gente' => $validated['modo_gente'],
                    'updated_by' => $request->user()?->id,
                ],
            );
        }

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
        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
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
     * Alterna Ausentismo o Llegadas Tarde de UD, iniciando en 100%.
     * POST /modules/gente/plan-premiacion/toggle-gente
     */
    public function toggleGente(Request $request): \Illuminate\Http\RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes'            => ['required', 'integer', 'min:1', 'max:12'],
            'anio'           => ['required', 'integer', 'min:2000', 'max:2100'],
            'tipo'           => ['required', 'string', 'in:ausentismo,llegadas_tarde'],
            'centro'         => ['required', 'string', 'in:UD'],
        ]);
        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }
        if ($this->modoGenteParaPeriodo($validated['mes'], $validated['anio'], 'UD') === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO) {
            return back()->withErrors(['modo_gente' => 'El módulo Gente está en modo automático para este período.']);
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

        $field = $validated['tipo'] === 'ausentismo'
            ? 'ausentismo_ud_ok'
            : 'llegadas_tarde_ok';
        $record->{$field} = ! $record->{$field};
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back();
    }

    private function esConductorEnPeriodo(Colaborador $colaborador, int $mes, int $anio, string $centro): bool
    {
        if (empty($colaborador->cedula) && empty($colaborador->nombre_completo)) {
            return false;
        }

        $eventos = DB::table('eventos_tripulacion')
            ->whereMonth('fecha', $mes)
            ->whereYear('fecha', $anio)
            ->whereDate('fecha', '<=', Carbon::today()->toDateString())
            ->where(function ($query) use ($centro): void {
                $query->where('centro', strtoupper($centro))
                    ->orWhereNull('centro');
            })
            ->whereNotNull('cargo')
            ->whereRaw("TRIM(cargo) <> ''")
            ->get(['cargo', 'documento', 'nombre'])
            ->filter(function ($evento) use ($colaborador): bool {
                $documentoEvento = PlanPremiacionSupport::normalizeKey($evento->documento ?? '');
                $documentoColaborador = PlanPremiacionSupport::normalizeKey($colaborador->cedula ?? '');
                $nombreEvento = PlanPremiacionSupport::normalizeKey($evento->nombre ?? '');
                $nombreColaborador = PlanPremiacionSupport::normalizeKey($colaborador->nombre_completo ?? '');

                return ($documentoColaborador !== '' && $documentoEvento === $documentoColaborador)
                    || ($nombreColaborador !== '' && $nombreEvento === $nombreColaborador);
            });

        $cedula = PlanPremiacionSupport::normalizeKey($colaborador->cedula ?? '');
        $nombre = PlanPremiacionSupport::normalizeKey($colaborador->nombre_completo ?? '');
        if ($eventos->contains(function ($evento) use ($cedula, $nombre): bool {
            $coincideCedula = $cedula !== ''
                && PlanPremiacionSupport::normalizeKey($evento->documento ?? '') === $cedula;
            $coincideNombre = $nombre !== ''
                && PlanPremiacionSupport::normalizeKey($evento->nombre ?? '') === $nombre;

            return ($coincideCedula || $coincideNombre)
                && PlanPremiacionSupport::isConductor($evento->cargo ?? '');
        })) {
            return true;
        }

        $checklists = (new ChecklistPremiacionService())->calcularPorPeriodo(
            [[
                'id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
                'nombre_completo' => $colaborador->nombre_completo,
                'cargo' => $colaborador->cargo,
            ]],
            [$mes],
            $anio,
            $centro
        )[$colaborador->id] ?? [];
        if (($checklists['pre']['dias_evaluables'] ?? 0) > 0) {
            return true;
        }

        $inspecciones5s = (new Inspeccion5sCumplimientoService())->calcularPorPeriodo(
            [['id' => $colaborador->id, 'cedula' => $colaborador->cedula, 'cargo' => $colaborador->cargo]],
            $mes,
            $anio,
            $centro
        )[$colaborador->id] ?? null;
        if (($inspecciones5s['dias_evaluables'] ?? 0) > 0) {
            return true;
        }

        return $eventos->isEmpty()
            && PlanPremiacionSupport::isConductor($colaborador->cargo);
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
        $cedula = PlanPremiacionSupport::normalizeKey($colaborador->cedula);

        return isset($ids[$colaborador->id]) || ($cedula !== '' && isset($cedulas[$cedula]));
    }
}
