<?php

namespace App\Services\Flota;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Support\PlanPremiacionSupport;

/**
 * Calcula el cumplimiento de la inspección 5S por colaborador y período.
 *
 * Regla de negocio:
 *   - Estaba programado y se realizó la inspección → 100 % (día cumplido)
 *   - Estaba programado y NO se realizó           →   0 % (día incumplido)
 *   - NO estaba programado                        → no cuenta (excluido del denominador)
 *
 * La asignación histórica define quién recibe el día. La elegibilidad 5S se
 * calcula sin depender de eventos_tripulacion ni de los datos Pre/Post.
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

        // ── 1. Días de planeación del centro y período ────────────────────────
        // Cada modulacion_item es una ruta/vehículo de un día. Una modulación
        // (con fecha) puede tener varios items (vehículos).
        $items = DB::table('modulacion_items as mi')
            ->join('modulaciones as m', 'mi.modulacion_id', '=', 'm.id')
            ->whereNull('m.deleted_at')
            ->where('m.centro', $centro)
            ->whereMonth('m.fecha', $mes)
            ->whereYear('m.fecha', $anio)
            ->whereDate('m.fecha', '<=', now()->toDateString())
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
                ->whereMonth('inspecciones.fecha', $mes)
                ->whereYear('inspecciones.fecha', $anio)
                ->select([
                    'inspecciones.modulacion_item_id',
                    'asignaciones.colaborador_id',
                    'asignaciones.tipo',
                    'asignaciones.asignado_en',
                    'asignaciones.reemplazado_en',
                    'evaluaciones.estado',
                ])
                ->selectRaw('COUNT(evidencias.id) as evidencias_count')
                ->groupBy(
                    'inspecciones.modulacion_item_id',
                    'asignaciones.id',
                    'asignaciones.colaborador_id',
                    'asignaciones.tipo',
                    'asignaciones.asignado_en',
                    'asignaciones.reemplazado_en',
                    'evaluaciones.estado'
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

        // ── 3. Mapas de búsqueda de colaboradores ─────────────────────────────
        // Indexamos por id y por cédula normalizada para coincidencia rápida.
        $colaboradoresPorId     = collect($colaboradores)->keyBy('id');
        $colaboradoresPorCedula = collect($colaboradores)
            ->filter(fn ($c) => ! empty($c['cedula']))
            ->keyBy(fn ($c) => $this->normalizarCedula($c['cedula']));

        // ── 4. Contar los días de cada asignación y conservar cumplimientos previos ──
        $diasPorColaborador = [];

        foreach ($items as $item) {
            $fecha  = $item->fecha;
            $responsable = $this->resolverColaboradorId(
                ! empty($item->colaborador_id) ? (int) $item->colaborador_id : null,
                ! empty($item->cedula) ? trim($item->cedula) : null,
                $colaboradoresPorId,
                $colaboradoresPorCedula
            );
            if ($responsable === null) {
                continue;
            }

            $asignaciones = $asignacionesPorItem->get((int) $item->item_id, collect());

            if ($asignaciones->isNotEmpty()) {
                foreach ($asignaciones as $asignacion) {
                    if ($asignacion->estado === 'no_aplica') {
                        continue;
                    }

                    $cumplio = $asignacion->estado === 'realizada'
                        && (int) $asignacion->evidencias_count > 0;
                    if (! $cumplio && $asignacion->reemplazado_en !== null) {
                        continue;
                    }

                    $responsableId = (int) $asignacion->colaborador_id;
                    if (! $colaboradoresPorId->has($responsableId)) {
                        continue;
                    }

                    $colaboradorResponsable = $colaboradoresPorId->get($responsableId);
                    $cargoPlanificado = trim((string) ($item->cargo ?? ''));
                    $esConductor = $asignacion->tipo === 'rescate'
                        || PlanPremiacionSupport::isConductor(
                            $cargoPlanificado !== '' ? $cargoPlanificado : ($colaboradorResponsable['cargo'] ?? '')
                        );
                    if (! $esConductor) {
                        continue;
                    }

                    if (! isset($diasPorColaborador[$responsableId][$fecha]) || $cumplio) {
                        $diasPorColaborador[$responsableId][$fecha] = $cumplio;
                    }
                }

                continue;
            }

            $cargoPlanificado = trim((string) ($item->cargo ?? ''));
            $cargoResponsable = $cargoPlanificado !== ''
                ? $cargoPlanificado
                : ($colaboradoresPorId->get($responsable)['cargo'] ?? '');
            if (! PlanPremiacionSupport::isConductor($cargoResponsable)) {
                continue;
            }

            if ($inspeccionesSinAsignaciones->has($item->item_id)) {
                $responsable = (int) $inspeccionesSinAsignaciones->get($item->item_id)->colaborador_id;
                if (! $colaboradoresPorId->has($responsable)) {
                    continue;
                }
                $cumplio = true;
            } else {
                $cumplio = false;
            }

            if ($responsable === null || ! $colaboradoresPorId->has($responsable)) {
                continue;
            }

            if (! isset($diasPorColaborador[$responsable][$fecha]) || $cumplio) {
                $diasPorColaborador[$responsable][$fecha] = $cumplio;
            }
        }

        // ── 5. Calcular métricas por colaborador ──────────────────────────────
        $totalDiasLaborales = $this->diasLaborales($mes, $anio);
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

    /**
     * Resuelve el colaborador_id a partir del id directo o de la cédula,
     * cruzando contra la lista de colaboradores del período.
     */
    private function resolverColaboradorId(
        ?int $colaboradorId,
        ?string $cedula,
        Collection $porId,
        Collection $porCedula
    ): ?int {
        if ($colaboradorId && $porId->has($colaboradorId)) {
            return $colaboradorId;
        }

        if (! empty($cedula)) {
            $key  = $this->normalizarCedula($cedula);
            $colab = $porCedula->get($key);
            if ($colab) {
                return $colab['id'];
            }
        }

        return null;
    }

    /**
     * Número aproximado de días laborales (lunes–viernes) en el mes.
     * Usado únicamente para el cálculo de "días excluidos".
     */
    private function diasLaborales(int $mes, int $anio): int
    {
        $inicio   = \Carbon\Carbon::create($anio, $mes, 1);
        $hoy      = \Carbon\Carbon::today();
        $fin      = $inicio->copy()->endOfMonth();

        // Si el mes es el actual, solo contamos hasta hoy
        if ($fin->gt($hoy)) {
            $fin = $hoy;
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

    private function normalizarCedula(mixed $cedula): string
    {
        return preg_replace('/\D/', '', trim((string) $cedula)) ?? '';
    }
}
