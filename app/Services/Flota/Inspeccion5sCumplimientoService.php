<?php

namespace App\Services\Flota;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/**
 * Calcula el cumplimiento de la inspección 5S por colaborador y período.
 *
 * Regla de negocio:
 *   - Solo cuenta una evaluación 5S realizada y guardada.
 *   - Una planeación sin una evaluación real no genera calificación.
 *
 * La asignación de la evaluación define quién recibe el día; no se depende de
 * eventos_tripulacion ni de los datos Pre/Post.
 *
 * Fórmula:
 *   porcentaje = dias_cumplidos / dias_evaluables × 100
 */
class Inspeccion5sCumplimientoService
{
    /**
     * Calcula el cumplimiento 5S para un conjunto de colaboradores en un período.
     *
     * @param  array<int, array{id: int, cedula: string|null, cargo?: string|null}>  $colaboradores
     *         Colaboradores que se puntuarán: id, cédula y cargo opcional.
     * @param  int     $mes   1–12
     * @param  int     $anio  Año calendario
     * @param  string  $centro 'UC' o 'UD'
     *
     * @return array<int, array{
     *   colaborador_id: int,
     *   dias_evaluables: int,
     *   dias_cumplidos: int,
     *   dias_incumplidos: int,
     *   dias_excluidos: int,
     *   porcentaje: float|null,
     *   porcentaje_label: string,
     * }>
     *   Indexado por colaborador_id.
     */
    public function calcularPorPeriodo(array $colaboradores, int $mes, int $anio, string $centro): array
    {
        if (empty($colaboradores)) {
            return [];
        }

        $inicioImplementacion = Carbon::parse(
            (string) config('plan-premiacion.fecha_inicio_5s', '2026-12-18')
        )->startOfDay();
        $inicioPeriodo = Carbon::create($anio, $mes, 1)->startOfDay();
        $finPeriodo = $inicioPeriodo->copy()->endOfMonth();
        if ($inicioPeriodo->lt($inicioImplementacion)) {
            $inicioPeriodo = $inicioImplementacion->copy();
        }
        $finPeriodo = $finPeriodo->min(Carbon::today());

        // ── 1. Días de planeación del centro y período ────────────────────────
        // Cada modulacion_item es una ruta/vehículo de un día. Una modulación
        // (con fecha) puede tener varios items (vehículos).
        $items = DB::table('modulacion_items as mi')
            ->join('modulaciones as m', 'mi.modulacion_id', '=', 'm.id')
            ->whereNull('m.deleted_at')
            ->where('m.centro', $centro)
            ->whereDate('m.fecha', '>=', $inicioPeriodo->toDateString())
            ->whereDate('m.fecha', '<=', $finPeriodo->toDateString())
            ->whereNotNull('mi.doc_tras')
            ->whereRaw("TRIM(mi.doc_tras) <> ''")
            ->select([
                'mi.id as item_id',
                'm.id as modulacion_id',
                'm.fecha',
                'mi.placa',
                'mi.colaborador_id',
                'mi.cedula',
                'mi.tripulacion',
                'mi.cargo',
            ])
            ->get();

        // ── 2. Responsabilidad y evidencia por evaluación individual ─────────
        $asignacionesPorItem = collect();
        $itemIds = $items->pluck('item_id')->all();
        if ($itemIds !== []) {
            $asignacionesPorItem = DB::table('vehiculo_inspeccion_5s_asignaciones as asignaciones')
                ->join('vehiculo_inspecciones_5s as inspecciones', 'inspecciones.id', '=', 'asignaciones.inspeccion_id')
                ->leftJoin('vehiculo_inspeccion_5s_evaluaciones as evaluaciones', 'evaluaciones.asignacion_id', '=', 'asignaciones.id')
                ->leftJoin('vehiculo_inspeccion_5s_evidencias as evidencias', 'evidencias.evaluacion_id', '=', 'evaluaciones.id')
                ->whereIn('inspecciones.modulacion_item_id', $itemIds)
                ->where('inspecciones.centro', $centro)
                ->whereDate('inspecciones.fecha', '>=', $inicioPeriodo->toDateString())
                ->whereDate('inspecciones.fecha', '<=', $finPeriodo->toDateString())
                ->select([
                    'inspecciones.modulacion_item_id',
                    'asignaciones.colaborador_id',
                    'asignaciones.tipo',
                    'asignaciones.asignado_en',
                    'asignaciones.reemplazado_en',
                    'evaluaciones.estado',
                    'evaluaciones.realizado_por_colaborador_id',
                ])
                ->selectRaw('COUNT(evidencias.id) as evidencias_count')
                ->groupBy(
                    'inspecciones.modulacion_item_id',
                    'asignaciones.id',
                    'asignaciones.colaborador_id',
                    'asignaciones.tipo',
                    'asignaciones.asignado_en',
                    'asignaciones.reemplazado_en',
                    'evaluaciones.estado',
                    'evaluaciones.realizado_por_colaborador_id'
                )
                ->orderBy('asignaciones.asignado_en')
                ->orderBy('asignaciones.id')
                ->get()
                ->groupBy('modulacion_item_id');
        }

        $inspeccionesSinAsignaciones = collect();
        if ($itemIds !== []) {
            $inspeccionesSinAsignaciones = DB::table('vehiculo_inspecciones_5s')
                ->whereIn('modulacion_item_id', $itemIds)
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('vehiculo_inspeccion_5s_asignaciones')
                        ->whereColumn(
                            'vehiculo_inspeccion_5s_asignaciones.inspeccion_id',
                            'vehiculo_inspecciones_5s.id'
                        );
                })
                ->whereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('vehiculo_inspeccion_5s_evidencias')
                        ->whereColumn(
                            'vehiculo_inspeccion_5s_evidencias.inspeccion_id',
                            'vehiculo_inspecciones_5s.id'
                        );
                })
                ->get(['modulacion_item_id', 'colaborador_id'])
                ->keyBy('modulacion_item_id');
        }

        // ── 3. Índice de colaboradores ───────────────────────────────────────
        $colaboradoresPorId     = collect($colaboradores)->keyBy('id');

        // ── 4. Contar únicamente días con una evaluación real ────────────────
        $diasPorColaborador = [];

        foreach ($items as $item) {
            $fecha  = $item->fecha;
            $asignaciones = $asignacionesPorItem->get((int) $item->item_id, collect());
            $realizadores = [];

            foreach ($asignaciones as $asignacion) {
                $cumplio = $asignacion->estado === 'realizada'
                    && (int) $asignacion->evidencias_count > 0;
                if (! $cumplio) {
                    continue;
                }
                $realizadorId = ! empty($asignacion->realizado_por_colaborador_id)
                    ? (int) $asignacion->realizado_por_colaborador_id
                    : (int) $asignacion->colaborador_id;
                if ($colaboradoresPorId->has($realizadorId)) {
                    $realizadores[$realizadorId] = true;
                }
            }

            if ($asignaciones->isEmpty()
                && $inspeccionesSinAsignaciones->has((int) $item->item_id)) {
                $realizadorLegado = (int) $inspeccionesSinAsignaciones
                    ->get((int) $item->item_id)
                    ->colaborador_id;
                if ($colaboradoresPorId->has($realizadorLegado)) {
                    $realizadores[$realizadorLegado] = true;
                }
            }

            $this->registrarCalificacionDelItem(
                $diasPorColaborador,
                $fecha,
                $realizadores,
                $colaboradoresPorId
            );
        }

        // ── 5. Calcular métricas por colaborador ──────────────────────────────
        $totalDiasLaborales = $this->diasLaborales($inicioPeriodo, $finPeriodo);
        $resultado = [];

        foreach ($colaboradores as $colab) {
            $id      = $colab['id'];
            $diasMap = $diasPorColaborador[$id] ?? [];

            $diasEvaluables  = count($diasMap);
            $diasCumplidos   = count(array_filter($diasMap));
            $diasIncumplidos = $diasEvaluables - $diasCumplidos;
            $diasExcluidos   = max(0, $totalDiasLaborales - $diasEvaluables);

            if ($diasEvaluables === 0) {
                $porcentaje = null;
                $label      = 'N/A';
            } else {
                $porcentaje = round(($diasCumplidos / $diasEvaluables) * 100, 2);
                $label      = number_format($porcentaje, 1, ',', '.').'%';
            }

            $resultado[$id] = [
                'colaborador_id'  => $id,
                'dias_evaluables' => $diasEvaluables,
                'dias_cumplidos'  => $diasCumplidos,
                'dias_incumplidos' => $diasIncumplidos,
                'dias_excluidos'  => $diasExcluidos,
                'porcentaje'      => $porcentaje,
                'porcentaje_label' => $label,
            ];
        }

        return $resultado;
    }

    // ── Helpers privados ──────────────────────────────────────────────────────

    /** Registra una sola calificación por colaborador y día con evaluación real. */
    private function registrarCalificacionDelItem(
        array &$diasPorColaborador,
        string $fecha,
        array $realizadores,
        Collection $colaboradoresPorId
    ): void {
        foreach (array_keys($realizadores) as $realizadorId) {
            if ($colaboradoresPorId->has($realizadorId)) {
                $diasPorColaborador[$realizadorId][$fecha] = true;
            }
        }
    }

    /**
     * Número aproximado de días laborales (lunes–viernes) en el período aplicable.
     * Usado únicamente para el cálculo de "días excluidos".
     */
    private function diasLaborales(Carbon $inicio, Carbon $fin): int
    {
        if ($inicio->gt($fin)) {
            return 0;
        }

        $count = 0;
        $dia   = $inicio->copy();
        while ($dia->lte($fin)) {
            if (! $dia->isWeekend()) {
                $count++;
            }
            $dia->addDay();
        }

        return $count;
    }
}
