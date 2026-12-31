<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones')
            || Schema::hasColumn('vehiculo_inspeccion_5s_evaluaciones', 'kilometraje_segunda_jornada')) {
            return;
        }

        Schema::table('vehiculo_inspeccion_5s_evaluaciones', function (Blueprint $table): void {
            $table->decimal('kilometraje_segunda_jornada', 12, 2)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones')
            && Schema::hasColumn('vehiculo_inspeccion_5s_evaluaciones', 'kilometraje_segunda_jornada')) {
            Schema::table('vehiculo_inspeccion_5s_evaluaciones', function (Blueprint $table): void {
                $table->dropColumn('kilometraje_segunda_jornada');
            });
        }
    }
};
