<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $fechaInicio = '2026-10-01';
        $modulacionesAnteriores = DB::table('modulaciones')
            ->select('id')
            ->whereDate('fecha', '<', $fechaInicio);
        $itemsAnteriores = DB::table('modulacion_items')
            ->select('id')
            ->whereIn('modulacion_id', $modulacionesAnteriores);
        $sacAnterior = $this->sacAnteriorAlInicio();
        $sacAnteriores = $sacAnterior->select('id');

        $referenciaSacVigente = DB::table('sac')
            ->whereIn('modulacion_id', $modulacionesAnteriores)
            ->whereNotIn('id', $sacAnteriores)
            ->exists();
        $referenciaInspeccionVigente = DB::table('vehiculo_inspecciones_5s')
            ->where(function ($query) use ($fechaInicio, $modulacionesAnteriores, $itemsAnteriores): void {
                $query->whereIn('modulacion_id', $modulacionesAnteriores)
                    ->orWhereIn('modulacion_item_id', $itemsAnteriores);
            })
            ->where(function ($query) use ($fechaInicio): void {
                $query->whereNull('fecha')
                    ->orWhereDate('fecha', '>=', $fechaInicio);
            })
            ->exists();

        if ($referenciaSacVigente || $referenciaInspeccionVigente) {
            throw new RuntimeException(
                'No se pueden eliminar modulaciones anteriores a octubre de 2026: existen casos SAC o inspecciones 5S vigentes vinculados a ellas.'
            );
        }

        DB::transaction(function () use ($fechaInicio): void {
            $this->sacAnteriorAlInicio()->delete();

            DB::table('vehiculo_inspecciones_5s')
                ->whereDate('fecha', '<', $fechaInicio)
                ->delete();

            DB::table('evaluaciones_owd')
                ->whereDate('fecha_evaluacion', '<', $fechaInicio)
                ->delete();

            DB::table('acis')
                ->whereDate('fecha_incidente', '<', $fechaInicio)
                ->delete();

            DB::table('geovictoria_asistencias')
                ->whereDate('fecha', '<', $fechaInicio)
                ->delete();

            DB::table('eventos_tripulacion')
                ->whereDate('fecha', '<', $fechaInicio)
                ->delete();

            $this->eliminarPeriodosAnteriores('colaborador_calificaciones');
            $this->eliminarPeriodosAnteriores('checklist_plan_premiacion');
            $this->eliminarPeriodosAnteriores('plan_premiacion_gente_configuraciones');

            DB::table('modulaciones')
                ->whereDate('fecha', '<', $fechaInicio)
                ->delete();
        });
    }

    public function down(): void
    {
        // Deletions cannot be reversed; restore a backup before applying this migration if needed.
    }

    private function sacAnteriorAlInicio(): Builder
    {
        return DB::table('sac')->where(function ($query): void {
            $query->whereDate('fecha', '<', '2026-10-01')
                ->orWhere(function ($query): void {
                    $query->whereNotNull('anio')
                        ->where('anio', '<>', '')
                        ->where('anio', '<', '2026');
                })
                ->orWhere(function ($query): void {
                    $query->where('anio', '2026')
                        ->whereIn('mes', ['1', '2', '3', '4', '5', '6', '7', '8', '9', '01', '02', '03', '04', '05', '06', '07', '08', '09']);
                });
        });
    }

    private function eliminarPeriodosAnteriores(string $tabla): void
    {
        DB::table($tabla)
            ->where('anio', '<', 2026)
            ->orWhere(function ($query): void {
                $query->where('anio', 2026)
                    ->where('mes', '<', 10);
            })
            ->delete();
    }
};
