<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('modulacion_novedades')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("
                DELETE duplicada
                FROM modulacion_novedades AS duplicada
                INNER JOIN modulacion_novedades AS conservada
                    ON conservada.modulacion_id = duplicada.modulacion_id
                    AND conservada.colaborador_id = duplicada.colaborador_id
                    AND conservada.id < duplicada.id
                WHERE duplicada.colaborador_id IS NOT NULL
            ");

            return;
        }

        $idsDuplicados = DB::table('modulacion_novedades')
            ->whereNotNull('colaborador_id')
            ->selectRaw('MIN(id) AS conservar_id, modulacion_id, colaborador_id')
            ->groupBy('modulacion_id', 'colaborador_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($idsDuplicados as $grupo) {
            DB::table('modulacion_novedades')
                ->where('modulacion_id', $grupo->modulacion_id)
                ->where('colaborador_id', $grupo->colaborador_id)
                ->where('id', '!=', $grupo->conservar_id)
                ->delete();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // La limpieza de datos no es reversible: los duplicados eliminados no pueden recuperarse.
    }
};
