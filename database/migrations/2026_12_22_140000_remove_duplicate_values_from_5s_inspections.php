<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculo_inspecciones_5s')
            || ! Schema::hasTable('vehiculo_inspeccion_5s_asignaciones')
            || ! Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones')) {
            return;
        }

        $campos = [
            'kilometraje_actual' => 'kilometraje_actual',
            'observaciones_generales' => 'observaciones',
            'firma_conductor' => 'firma_conductor',
            'firmado_conductor_at' => 'firmado_conductor_at',
            'firma_flota' => 'firma_flota',
            'firmado_flota_at' => 'firmado_flota_at',
            'usuario_flota_id' => 'usuario_flota_id',
        ];

        foreach ($campos as $campoInspeccion => $campoEvaluacion) {
            if (! Schema::hasColumn('vehiculo_inspecciones_5s', $campoInspeccion)
                || ! Schema::hasColumn('vehiculo_inspeccion_5s_evaluaciones', $campoEvaluacion)) {
                continue;
            }

            DB::table('vehiculo_inspecciones_5s as inspecciones')
                ->whereNotNull("inspecciones.{$campoInspeccion}")
                ->whereExists(function ($query) use ($campoInspeccion, $campoEvaluacion): void {
                    $query->selectRaw('1')
                        ->from('vehiculo_inspeccion_5s_asignaciones as asignaciones')
                        ->join(
                            'vehiculo_inspeccion_5s_evaluaciones as evaluaciones',
                            'evaluaciones.asignacion_id',
                            '=',
                            'asignaciones.id'
                        )
                        ->whereColumn('asignaciones.inspeccion_id', 'inspecciones.id')
                        ->whereColumn(
                            "evaluaciones.{$campoEvaluacion}",
                            "inspecciones.{$campoInspeccion}"
                        );
                })
                ->update([$campoInspeccion => null]);
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Duplicate 5S inspection values were cleared after preserving them on their evaluations.'
        );
    }
};
