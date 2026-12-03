<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('actas_taller_novedades', function (Blueprint $table) {
            $table->text('sustitucion_componentes_detalle')->nullable()->after('sustitucion_componentes');
            $table->text('ajustes_calibraciones_detalle')->nullable()->after('ajustes_calibraciones');
            $table->text('prueba_funcionamiento_detalle')->nullable()->after('prueba_funcionamiento');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('actas_taller_novedades', function (Blueprint $table) {
            $table->dropColumn([
                'sustitucion_componentes_detalle',
                'ajustes_calibraciones_detalle',
                'prueba_funcionamiento_detalle',
            ]);
        });
    }
};
