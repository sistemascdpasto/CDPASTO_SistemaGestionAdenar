<?php

namespace App\Services\Seguridad;

use Illuminate\Support\Facades\DB;

class EvaluacionOwdIndicadoresService
{
    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorPillar(?string $fechaDesde, ?string $fechaHasta): array
    {
        return $this->cumplimientoPorColumna('e.pillar', $fechaDesde, $fechaHasta);
    }

    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorAgencia(?string $fechaDesde, ?string $fechaHasta): array
    {
        return $this->cumplimientoPorColumna('e.agencia', $fechaDesde, $fechaHasta);
    }

    /**
     * @return array<int, array{grupo: string, total: int, porcentaje: float}>
     */
    public function cumplimientoPorProceso(?string $fechaDesde, ?string $fechaHasta): array
    {
        return $this->cumplimientoPorColumna('p.proceso', $fechaDesde, $fechaHasta);
    }

    /**
     * @return array<int, array{grupo: string, total: int}>
     */
    public function tareasMasIncumplidas(?string $fechaDesde, ?string $fechaHasta): array
    {
        return DB::table('evaluacion_owd_preguntas as p')
            ->join('evaluaciones_owd as e', 'e.id', '=', 'p.evaluacion_owd_id')
            ->when($fechaDesde, fn ($query, $fecha) => $query->whereDate('e.fecha_evaluacion', '>=', $fecha))
            ->when($fechaHasta, fn ($query, $fecha) => $query->whereDate('e.fecha_evaluacion', '<=', $fecha))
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
    private function cumplimientoPorColumna(string $columnaCalificada, ?string $fechaDesde, ?string $fechaHasta): array
    {
        return DB::table('evaluacion_owd_preguntas as p')
            ->join('evaluaciones_owd as e', 'e.id', '=', 'p.evaluacion_owd_id')
            ->when($fechaDesde, fn ($query, $fecha) => $query->whereDate('e.fecha_evaluacion', '>=', $fecha))
            ->when($fechaHasta, fn ($query, $fecha) => $query->whereDate('e.fecha_evaluacion', '<=', $fecha))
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

}
