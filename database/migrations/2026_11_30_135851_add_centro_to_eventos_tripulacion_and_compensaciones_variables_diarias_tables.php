<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventos_tripulacion', function (Blueprint $table) {
            $table->string('centro', 2)->nullable();
            $table->index(['centro', 'fecha'], 'eventos_tripulacion_centro_fecha_index');
        });

        Schema::table('compensaciones_variables_diarias', function (Blueprint $table) {
            $table->string('centro', 2)->nullable();
            $table->dropUnique('cvd_cedula_fecha_unique');
            $table->unique(['cedula', 'fecha', 'centro'], 'cvd_cedula_fecha_centro_unique');
            $table->index(['centro', 'fecha'], 'cvd_centro_fecha_index');
        });
    }

    public function down(): void
    {
        $duplicadosPorCentro = \Illuminate\Support\Facades\DB::table('compensaciones_variables_diarias')
            ->select('cedula', 'fecha')
            ->whereNotNull('cedula')
            ->whereNotNull('fecha')
            ->groupBy('cedula', 'fecha')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicadosPorCentro) {
            throw new \RuntimeException(
                'No se puede revertir la clave por centro: existen colaboradores con compensación en UC y UD el mismo día.'
            );
        }

        Schema::table('compensaciones_variables_diarias', function (Blueprint $table) {
            $table->dropIndex('cvd_centro_fecha_index');
            $table->dropUnique('cvd_cedula_fecha_centro_unique');
            $table->unique(['cedula', 'fecha'], 'cvd_cedula_fecha_unique');
            $table->dropColumn('centro');
        });

        Schema::table('eventos_tripulacion', function (Blueprint $table) {
            $table->dropIndex('eventos_tripulacion_centro_fecha_index');
            $table->dropColumn('centro');
        });
    }
};
