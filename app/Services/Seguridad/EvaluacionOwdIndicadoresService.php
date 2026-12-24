<?php

namespace App\Services\Seguridad;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EvaluacionOwdIndicadoresService
{
    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorPillar(int $mes, int $anio): array
    {
        return $this->cumplimientoPorColumna('e.pillar', $mes, $anio);
    }

    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorAgencia(int $mes, int $anio): array
    {
        return $this->cumplimientoPorColumna('e.agencia', $mes, $anio);
    }

    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorProceso(int $mes, int $anio): array
    {
        return $this->cumplimientoPorColumna('p.proceso', $mes, $anio);
    }

    /**
     * @return array<int, array{grupo: string, total: int}>
     */
    public function tareasMasIncumplidas(int $mes, int $anio): array
    {
        [$desde, $hasta] = $this->rango($mes, $anio);

        return DB::table('evaluacion_owd_preguntas as p')
            ->join('evaluaciones_owd as e', 'e.id', '=', 'p.evaluacion_owd_id')
            ->whereBetween('e.fecha_evaluacion', [$desde, $hasta])
            ->whereNotNull('p.tarea')
            ->where('p.tarea', '!=', '')
            ->whereNotIn('p.puntuacion', ['OK', 'Not Applicable'])
            ->select('p.tarea as grupo', DB::raw('count(*) as total'))
            ->groupBy('p.tarea')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($fila) => [
                'grupo' => (string) $fila->grupo,
                'total' => (int) $fila->total,
            ])
            ->all();
    }

    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    private function cumplimientoPorColumna(string $columnaCalificada, int $mes, int $anio): array
    {
        [$desde, $hasta] = $this->rango($mes, $anio);

        return DB::table('evaluacion_owd_preguntas as p')
            ->join('evaluaciones_owd as e', 'e.id', '=', 'p.evaluacion_owd_id')
            ->whereBetween('e.fecha_evaluacion', [$desde, $hasta])
            ->whereNotNull($columnaCalificada)
            ->where($columnaCalificada, '!=', '')
            ->where('p.puntuacion', '!=', 'Not Applicable')
            ->select(
                "{$columnaCalificada} as grupo",
                DB::raw('count(*) as total'),
                DB::raw("sum(case when p.puntuacion = 'OK' then 1 else 0 end) as ok"),
            )
            ->groupBy($columnaCalificada)
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($fila) => [
                'grupo' => (string) $fila->grupo,
                'total' => (int) $fila->total,
                'porcentaje' => $fila->total > 0 ? round(($fila->ok / $fila->total) * 100, 1) : 0.0,
            ])
            ->all();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function rango(int $mes, int $anio): array
    {
        $hasta = Carbon::create($anio, $mes, 1)->endOfMonth();
        $desde = $hasta->copy()->subMonths(3)->startOfDay();

        return [$desde, $hasta];
    }
}
