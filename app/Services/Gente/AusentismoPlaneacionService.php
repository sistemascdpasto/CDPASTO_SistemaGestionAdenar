<?php

namespace App\Services\Gente;

use App\Models\GeovictoriaAsistencia;
use App\Models\Reparto\Modulacion;
use App\Models\Seguridad\Colaborador;
use App\Support\PlanPremiacionSupport;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AusentismoPlaneacionService
{
    /**
     * @return array<int, array{
     *     fechas_programadas: array<int, string>,
     *     fechas_sin_entrada: array<int, string>,
     *     calculado_ok: bool
     * }>
     */
    public function calcularPorPeriodo(Collection $colaboradores, int $mes, int $anio): array
    {
        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth();
        $fin = $inicio->copy()->endOfMonth();
        $hoy = Carbon::today();

        if ($fin->greaterThan($hoy)) {
            $fin = $hoy;
        }

        if ($fin->lessThan($inicio)) {
            return [];
        }

        $colaboradoresPorId = $colaboradores->keyBy('id');
        $colaboradorPorIdentificador = [];
        $identificadores = [];

        foreach ($colaboradores as $colaborador) {
            foreach ([$colaborador->cedula, $colaborador->codigo_qr_skap] as $identificador) {
                $identificador = trim((string) $identificador);
                $clave = PlanPremiacionSupport::normalizeKey($identificador);

                if ($clave !== '') {
                    $colaboradorPorIdentificador[$clave] = (int) $colaborador->id;
                    $identificadores[$identificador] = true;
                    $identificadores[$clave] = true;
                }
            }
        }

        $programacion = [];
        $modulaciones = Modulacion::query()
            ->where('centro', 'UC')
            ->whereDate('fecha', '>=', $inicio->toDateString())
            ->whereDate('fecha', '<=', $fin->toDateString())
            ->with(['items:id,modulacion_id,colaborador_id,cedula,tripulacion'])
            ->get(['id', 'fecha']);

        $agregarProgramado = function ($colaboradorId, $cedula, string $fecha) use (
            &$programacion,
            $colaboradoresPorId,
            $colaboradorPorIdentificador
        ): void {
            $id = $colaboradorId !== null && isset($colaboradoresPorId[(int) $colaboradorId])
                ? (int) $colaboradorId
                : null;

            if ($id === null) {
                $clave = PlanPremiacionSupport::normalizeKey((string) ($cedula ?? ''));
                $id = $clave !== '' ? ($colaboradorPorIdentificador[$clave] ?? null) : null;
            }

            if ($id !== null) {
                $programacion[$id][$fecha] = true;
            }
        };

        foreach ($modulaciones as $modulacion) {
            $fecha = Carbon::parse($modulacion->fecha)->toDateString();

            foreach ($modulacion->items as $item) {
                $agregarProgramado($item->colaborador_id, $item->cedula, $fecha);

                foreach ($item->tripulacion ?? [] as $miembro) {
                    if (is_array($miembro)) {
                        $agregarProgramado($miembro['colaborador_id'] ?? null, $miembro['cedula'] ?? null, $fecha);
                    }
                }
            }
        }

        $entradas = [];
        if ($identificadores !== []) {
            $asistencias = GeovictoriaAsistencia::query()
                ->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
                ->whereIn('identificador', array_keys($identificadores))
                ->get(['identificador', 'fecha', 'entrada']);

            foreach ($asistencias as $asistencia) {
                if (trim((string) $asistencia->entrada) === '') {
                    continue;
                }

                $clave = PlanPremiacionSupport::normalizeKey($asistencia->identificador);
                $id = $colaboradorPorIdentificador[$clave] ?? null;
                if ($id !== null) {
                    $entradas[$id][$asistencia->fecha->format('Y-m-d')] = true;
                }
            }
        }

        $resultado = [];
        foreach ($colaboradores as $colaborador) {
            $fechas = array_keys($programacion[(int) $colaborador->id] ?? []);
            sort($fechas);
            $fechasSinEntrada = array_values(array_filter(
                $fechas,
                fn (string $fecha) => ! isset($entradas[(int) $colaborador->id][$fecha])
            ));

            $resultado[(int) $colaborador->id] = [
                'fechas_programadas' => $fechas,
                'fechas_sin_entrada' => $fechasSinEntrada,
                'calculado_ok' => $fechasSinEntrada === [],
            ];
        }

        return $resultado;
    }
}
