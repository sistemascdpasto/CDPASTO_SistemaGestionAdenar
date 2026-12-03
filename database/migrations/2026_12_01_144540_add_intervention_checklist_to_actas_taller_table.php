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
        Schema::table('actas_taller', function (Blueprint $table) {
            $table->boolean('sustitucion_componentes')->nullable()->after('estado_acta');
            $table->text('sustitucion_componentes_detalle')->nullable()->after('sustitucion_componentes');
            $table->boolean('ajustes_calibraciones')->nullable()->after('sustitucion_componentes_detalle');
            $table->text('ajustes_calibraciones_detalle')->nullable()->after('ajustes_calibraciones');
            $table->boolean('prueba_funcionamiento')->nullable()->after('ajustes_calibraciones_detalle');
            $table->text('prueba_funcionamiento_detalle')->nullable()->after('prueba_funcionamiento');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('actas_taller', function (Blueprint $table) {
            $table->dropColumn([
                'sustitucion_componentes',
                'sustitucion_componentes_detalle',
                'ajustes_calibraciones',
                'ajustes_calibraciones_detalle',
                'prueba_funcionamiento',
                'prueba_funcionamiento_detalle',
            ]);
        });
    }
};
