<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $colaboradoresOperativos = DB::table('colaboradores')
            ->select('cedula')
            ->whereNotNull('cedula')
            ->whereNull('deleted_at')
            ->whereRaw("UPPER(TRIM(COALESCE(area, ''))) = ?", ['OPERATIVA']);

        DB::table('eventos_tripulacion')
            ->where(fn ($query) => $query
                ->whereNull('documento')
                ->orWhereNotIn('documento', $colaboradoresOperativos))
            ->update([
                'total_eventos' => 0,
                'excesos_tiempo_ruta' => null,
                'alertas_velocidad_curvas' => null,
                'adherencia_checklist_pre' => null,
                'adherencia_checklist_post' => null,
                'rendimiento_combustible' => null,
                'modulacion' => null,
                'adherencia_tiempo' => null,
                'entrega_en_rango' => null,
                'rechazos' => null,
                'rmd' => null,
            ]);
    }

    public function down(): void
    {
        // Cleared indicators cannot be restored.
    }
};
