<?php

namespace App\Services\Gente;

use Carbon\Carbon;
use App\Support\PlanPremiacionSupport;
use Illuminate\Support\Facades\DB;

class ChecklistPremiacionService
{
    /**
     * @param  array<int, array{id: int, cedula: string|null, nombre_completo?: string|null, cargo?: string|null}>  $colaboradores
     * @param  array<int, int>  $meses
     * @return array<int, array{pre: array<string, mixed>, post: array<string, mixed>}>
     */
    public function calcularPorPeriodo(array $colaboradores, array $meses, int $anio, string $centro): array
    {
        $meses = array_values(array_unique(array_filter(
            array_map('intval', $meses),
            fn (int $mes): bool => $mes >= 1 && $mes <= 12
        )));

        if ($colaboradores === [] || $meses === []) {
            return [];
        }

        $porId = collect($colaboradores)->keyBy('id');
        $porCedula = collect($colaboradores)
            ->filter(fn (array $colaborador): bool => PlanPremiacionSupport::normalizeKey($colaborador['cedula'] ?? '') !== '')
            ->keyBy(fn (array $colaborador): string => PlanPremiacionSupport::normalizeKey($colaborador['cedula'] ?? ''));
        $porNombre = collect($colaboradores)
            ->filter(fn (array $colaborador): bool => PlanPremiacionSupport::normalizeKey($colaborador['nombre_completo'] ?? '') !== '')
            ->keyBy(fn (array $colaborador): string => PlanPremiacionSupport::normalizeKey($colaborador['nombre_completo'] ?? ''));

        $monthExpr = PlanPremiacionSupport::monthExpression();
        $eventos = DB::table('eventos_tripulacion')
            ->whereIn($monthExpr('fecha'), $meses)
            ->whereYear('fecha', $anio)
            ->whereDate('fecha', '<=', Carbon::today()->toDateString())
            ->where(function ($query) use ($centro): void {
                $query->where('centro', strtoupper($centro))
                    ->orWhereNull('centro');
            })
            ->get([
                'fecha',
                'placa',
                'documento',
                'nombre',
                'cargo',
                'adherencia_checklist_pre',
                'adherencia_checklist_post',
            ]);

        $cargosPorCedula = [];
        $cargosPorNombre = [];
        foreach ($eventos as $evento) {
            $fecha = Carbon::parse($evento->fecha)->toDateString();
            $cargoEvento = PlanPremiacionSupport::normalizeKey($evento->cargo ?? '');
            if ($cargoEvento === '') {
                continue;
            }

            $esConductor = PlanPremiacionSupport::isConductor($cargoEvento);
            $placa = PlanPremiacionSupport::normalizeKey($evento->placa ?? '');
            $cedula = PlanPremiacionSupport::normalizeKey($evento->documento ?? '');
            $nombre = PlanPremiacionSupport::normalizeKey($evento->nombre ?? '');

            if ($cedula !== '') {
                $cargosPorCedula[$cedula][$fecha][$placa] = ($cargosPorCedula[$cedula][$fecha][$placa] ?? false) || $esConductor;
            }

            if ($nombre !== '') {
                $cargosPorNombre[$nombre][$fecha][$placa] = ($cargosPorNombre[$nombre][$fecha][$placa] ?? false) || $esConductor;
            }
        }

        $asignaciones = DB::table('modulacion_items as items')
            ->join('modulaciones as modulaciones', 'items.modulacion_id', '=', 'modulaciones.id')
            ->whereNull('modulaciones.deleted_at')
            ->where('modulaciones.centro', strtoupper($centro))
            ->whereIn($monthExpr('modulaciones.fecha'), $meses)
            ->whereYear('modulaciones.fecha', $anio)
            ->whereDate('modulaciones.fecha', '<=', Carbon::today()->toDateString())
            ->where(function ($query): void {
                $query->whereNotNull('items.colaborador_id')
                    ->orWhereNotNull('items.cedula');
            })
            ->get([
                'items.colaborador_id',
                'items.cedula',
                'items.nombres',
                'items.placa',
                'items.cargo',
                'modulaciones.fecha',
            ]);

        $diasAsignados = [];
        foreach ($asignaciones as $asignacion) {
            $colaborador = ! empty($asignacion->colaborador_id)
                ? $porId->get((int) $asignacion->colaborador_id)
                : null;

            if ($colaborador === null && ! empty($asignacion->cedula)) {
                $colaborador = $porCedula->get(PlanPremiacionSupport::normalizeKey($asignacion->cedula));
            }

            if ($colaborador === null && ! empty($asignacion->nombres)) {
                $colaborador = $porNombre->get(PlanPremiacionSupport::normalizeKey($asignacion->nombres));
            }

            if ($colaborador === null) {
                continue;
            }

            $fecha = Carbon::parse($asignacion->fecha)->toDateString();
            $placa = PlanPremiacionSupport::normalizeKey($asignacion->placa ?? '');
            $cedula = PlanPremiacionSupport::normalizeKey($asignacion->cedula ?? $colaborador['cedula'] ?? '');
            $nombre = PlanPremiacionSupport::normalizeKey($asignacion->nombres ?? $colaborador['nombre_completo'] ?? '');
            $tieneCargoEvento = ($cedula !== '' && array_key_exists($placa, $cargosPorCedula[$cedula][$fecha] ?? []))
                || ($nombre !== '' && array_key_exists($placa, $cargosPorNombre[$nombre][$fecha] ?? []));
            if (! $tieneCargoEvento) {
                continue;
            }

            $esConductor = $cedula !== '' && array_key_exists($placa, $cargosPorCedula[$cedula][$fecha] ?? [])
                ? $cargosPorCedula[$cedula][$fecha][$placa]
                : ($cargosPorNombre[$nombre][$fecha][$placa] ?? false);

            if (! $esConductor) {
                continue;
            }

            $diasAsignados[$colaborador['id']][$fecha][$placa] = true;
        }

        $cumplimientosPorCedula = [];
        $cumplimientosPorNombre = [];
        foreach ($eventos as $evento) {
            $fecha = Carbon::parse($evento->fecha)->toDateString();
            $placa = PlanPremiacionSupport::normalizeKey($evento->placa ?? '');
            $cumplimiento = [
                'pre' => is_numeric($evento->adherencia_checklist_pre)
                    && (float) $evento->adherencia_checklist_pre > 0,
                'post' => is_numeric($evento->adherencia_checklist_post)
                    && (float) $evento->adherencia_checklist_post > 0,
            ];

            $cedula = PlanPremiacionSupport::normalizeKey($evento->documento ?? '');
            if ($cedula !== '') {
                $cumplimientosPorCedula[$cedula][$fecha][$placa] = $this->combinarCumplimientos(
                    $cumplimientosPorCedula[$cedula][$fecha][$placa] ?? null,
                    $cumplimiento
                );
            }

            $nombre = PlanPremiacionSupport::normalizeKey($evento->nombre ?? '');
            if ($nombre !== '') {
                $cumplimientosPorNombre[$nombre][$fecha][$placa] = $this->combinarCumplimientos(
                    $cumplimientosPorNombre[$nombre][$fecha][$placa] ?? null,
                    $cumplimiento
                );
            }
        }

        $resultado = [];
        foreach ($colaboradores as $colaborador) {
            $id = $colaborador['id'];
            $dias = $diasAsignados[$id] ?? [];
            $cedula = PlanPremiacionSupport::normalizeKey($colaborador['cedula'] ?? '');
            $nombre = PlanPremiacionSupport::normalizeKey($colaborador['nombre_completo'] ?? '');

            $resultado[$id] = [
                'pre' => $this->resumirChecklist(
                    $dias,
                    'pre',
                    $cedula,
                    $nombre,
                    $cumplimientosPorCedula,
                    $cumplimientosPorNombre
                ),
                'post' => $this->resumirChecklist(
                    $dias,
                    'post',
                    $cedula,
                    $nombre,
                    $cumplimientosPorCedula,
                    $cumplimientosPorNombre
                ),
            ];
        }

        return $resultado;
    }

    private function resumirChecklist(
        array $dias,
        string $tipo,
        string $cedula,
        string $nombre,
        array $cumplimientosPorCedula,
        array $cumplimientosPorNombre
    ): array {
        $diasEvaluables = count($dias);
        $diasCumplidos = 0;

        foreach ($dias as $fecha => $placas) {
            $cumplio = false;
            foreach (array_keys($placas) as $placa) {
                $cumplio = $cumplio
                    || ($cumplimientosPorCedula[$cedula][$fecha][$placa][$tipo] ?? false)
                    || ($cumplimientosPorNombre[$nombre][$fecha][$placa][$tipo] ?? false);
            }

            if ($cumplio) {
                $diasCumplidos++;
            }
        }

        $porcentaje = $diasEvaluables > 0
            ? round(($diasCumplidos / $diasEvaluables) * 100, 2)
            : null;

        return [
            'dias_evaluables' => $diasEvaluables,
            'dias_cumplidos' => $diasCumplidos,
            'dias_incumplidos' => $diasEvaluables - $diasCumplidos,
            'porcentaje' => $porcentaje,
            'porcentaje_label' => $porcentaje === null
                ? 'Sin días'
                : number_format($porcentaje, $porcentaje === round($porcentaje) ? 0 : 1, ',', '.').'%',
            'puntos_ponderados' => $porcentaje === null
                ? 0.0
                : round(($porcentaje / 100) * PlanPremiacionSupport::PUNTAJE_COMPONENTE_FLOTA, 2),
        ];
    }

    private function combinarCumplimientos(?array $actual, array $nuevo): array
    {
        if ($actual === null) {
            return $nuevo;
        }

        return [
            'pre' => $actual['pre'] || $nuevo['pre'],
            'post' => $actual['post'] || $nuevo['post'],
        ];
    }

}
