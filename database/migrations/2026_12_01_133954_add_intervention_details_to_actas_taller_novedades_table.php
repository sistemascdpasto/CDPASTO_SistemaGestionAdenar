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
            $table->string('lugar_intervencion', 150)->nullable()->after('categoria');
            $table->text('sistemas_requieren_intervencion')->nullable()->after('lugar_intervencion');
            $table->text('observacion_solucion')->nullable()->after('sistemas_requieren_intervencion');
            $table->boolean('sustitucion_componentes')->nullable()->after('observacion_solucion');
            $table->boolean('ajustes_calibraciones')->nullable()->after('sustitucion_componentes');
            $table->boolean('prueba_funcionamiento')->nullable()->after('ajustes_calibraciones');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('actas_taller_novedades', function (Blueprint $table) {
            $table->dropColumn([
                'lugar_intervencion',
                'sistemas_requieren_intervencion',
                'observacion_solucion',
                'sustitucion_componentes',
                'ajustes_calibraciones',
                'prueba_funcionamiento',
            ]);
        });
    }
};
