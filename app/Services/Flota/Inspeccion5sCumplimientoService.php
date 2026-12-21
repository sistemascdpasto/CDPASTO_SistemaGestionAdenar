<?php

namespace App\Services\Flota;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calcula el cumplimiento de la inspección 5S por colaborador y período.
 *
 * Regla de negocio:
 *   - Estaba programado y se realizó la inspección → 100 % (día cumplido)
 *   - Estaba programado y NO se realizó           →   0 % (día incumplido)
 *   - NO estaba programado                        → no cuenta (excluido del denominador)
 *
 * Solo el colaborador cuyo colaborador_id aparece en la inspección recibe
 * la calificación de ese día. La tripulación conserva únicamente asignación.
 *
 * Fórmula:
 *   porcentaje = dias_cumplidos / dias_evaluables × 100
 */
class Inspeccion5sCumplimientoService
{
    /**
     * Calcula el cumplimiento 5S para un conjunto de colaboradores en un período.
     *
     * @param  array<int, array{id: int, cedula: string|null}>  $colaboradores
     *         Lista mínima de colaboradores: id y cedula.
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
            ->select([
                'mi.id as item_id',
                'm.id as modulacion_id',
                'm.fecha',
                'mi.placa',
                'mi.colaborador_id',
                'mi.cedula',
                'mi.tripulacion',
            ])
            ->get();

        // ── 2. Inspecciones realizadas en el período ──────────────────────────
        // Cada inspección individual está atribuida a su colaborador diligenciador.
        $placasYFechas = $items->map(fn ($i) => [
            'placa'  => strtoupper(trim($i->placa ?? '')),
            'fecha'  => $i->fecha,
            'centro' => $centro,
        ])->unique(fn ($r) => $r['placa'].'|'.$r['fecha'])->values();

        // Buscar inspecciones existentes para las combinaciones placa+fecha+centro
        $inspeccionesRealizadas = collect();
        if ($placasYFechas->isNotEmpty()) {
            // Construimos una consulta OR para cada par (placa, fecha)
            $inspeccionesRealizadas = DB::table('vehiculo_inspecciones_5s as inspecciones')
                ->join('vehiculos', 'vehiculos.id', '=', 'inspecciones.vehiculo_id')
                ->where('inspecciones.centro', $centro)
                ->whereMonth('inspecciones.fecha', $mes)
                ->whereYear('inspecciones.fecha', $anio)
                ->get(['vehiculos.placa', 'inspecciones.fecha', 'inspecciones.colaborador_id'])
                ->mapWithKeys(fn ($r) => [
                    strtoupper(trim($r->placa)).'|'.$r->fecha.'|'.$r->colaborador_id => true,
                ]);
        }

        $tripulantesPorItem = DB::table('vehiculo_inspeccion_5s_tripulantes as tripulantes')
            ->join(
                'vehiculo_inspecciones_5s as inspecciones',
                'inspecciones.id',
                '=',
                'tripulantes.inspeccion_id'
            )
            ->where('inspecciones.centro', $centro)
            ->whereMonth('inspecciones.fecha', $mes)
            ->whereYear('inspecciones.fecha', $anio)
            ->get(['inspecciones.modulacion_item_id', 'tripulantes.colaborador_id'])
            ->groupBy('modulacion_item_id')
            ->map(fn ($tripulantes) => $tripulantes
                ->pluck('colaborador_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all());

        // ── 3. Mapas de búsqueda de colaboradores ─────────────────────────────
        // Indexamos por id y por cédula normalizada para coincidencia rápida.
        $colaboradoresPorId     = collect($colaboradores)->keyBy('id');
        $colaboradoresPorCedula = collect($colaboradores)
            ->filter(fn ($c) => ! empty($c['cedula']))
            ->keyBy(fn ($c) => $this->normalizarCedula($c['cedula']));

        // ── 4. Construir mapa: colaborador_id → días de planeación ────────────
        // Para cada item de modulación determinamos qué colaboradores estaban
        // asignados (responsable principal + todos en la tripulación JSON).
        // Guardamos: fecha → true (programado), con estado de inspección.

        // Estructura: [colaborador_id => [fecha => bool (inspeccion_realizada)]]
        $diasPorColaborador = [];

        foreach ($items as $item) {
            $placa  = strtoupper(trim($item->placa ?? ''));
            $fecha  = $item->fecha;
            // Recopilar IDs y cédulas del item
            $asignados = $this->extraerAsignados($item);
            foreach ($tripulantesPorItem->get((int) $item->item_id, []) as $tripulanteId) {
                $asignados[] = [
                    'colaborador_id' => $tripulanteId,
                    'cedula' => null,
                ];
            }

            foreach ($asignados as $asignado) {
                $colaboradorId = $this->resolverColaboradorId(
                    $asignado['colaborador_id'],
                    $asignado['cedula'],
                    $colaboradoresPorId,
                    $colaboradoresPorCedula
                );

                if ($colaboradorId === null) {
                    continue;
                }

                $claveInsp = $placa.'|'.$fecha.'|'.$colaboradorId;
                $inspeccionOk = isset($inspeccionesRealizadas[$claveInsp]);

                // Si el colaborador ya tiene registrado este día con inspeccion=true,
                // no lo sobreescribimos con false (un día = resultado más favorable).
                if (! isset($diasPorColaborador[$colaboradorId][$fecha]) || $inspeccionOk) {
                    $diasPorColaborador[$colaboradorId][$fecha] = $inspeccionOk;
                }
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
     * Extrae la lista de asignados de un item de modulación:
     * el responsable principal más los miembros de la tripulación JSON.
     *
     * @return array<int, array{colaborador_id: int|null, cedula: string|null}>
     */
    private function extraerAsignados(object $item): array
    {
        $asignados = [];

        // Responsable principal
        if (! empty($item->colaborador_id) || ! empty($item->cedula)) {
            $asignados[] = [
                'colaborador_id' => ! empty($item->colaborador_id) ? (int) $item->colaborador_id : null,
                'cedula'         => ! empty($item->cedula) ? trim($item->cedula) : null,
            ];
        }

        // Tripulación JSON
        $tripulacion = json_decode((string) ($item->tripulacion ?? ''), true);
        if (is_array($tripulacion)) {
            foreach ($tripulacion as $miembro) {
                if (! is_array($miembro)) {
                    continue;
                }
                $asignados[] = [
                    'colaborador_id' => ! empty($miembro['colaborador_id']) ? (int) $miembro['colaborador_id'] : null,
                    'cedula'         => ! empty($miembro['cedula']) ? trim($miembro['cedula']) : null,
                ];
            }
        }

        return $asignados;
    }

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
