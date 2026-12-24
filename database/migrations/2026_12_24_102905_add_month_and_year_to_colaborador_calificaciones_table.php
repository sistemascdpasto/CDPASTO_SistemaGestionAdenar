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
        Schema::table('colaborador_calificaciones', function (Blueprint $table) {
            $table->unsignedTinyInteger('mes')->nullable();
            $table->unsignedSmallInteger('anio')->nullable();
            $table->unique(
                ['identificacion', 'modulo', 'anio', 'mes'],
                'colaborador_calificaciones_ident_modulo_periodo_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('colaborador_calificaciones', function (Blueprint $table) {
            $table->dropUnique('colaborador_calificaciones_ident_modulo_periodo_unique');
            $table->dropColumn(['mes', 'anio']);
        });
    }
};
