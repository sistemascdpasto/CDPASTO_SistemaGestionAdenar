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
        if (! Schema::hasTable('vehiculo_inspecciones_5s')) {
            return;
        }

        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            $table->dropUnique('inspeccion_5s_item_conductor_unique');
            $table->unique(['modulacion_item_id'], 'inspeccion_5s_item_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('vehiculo_inspecciones_5s')) {
            return;
        }

        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            $table->dropUnique('inspeccion_5s_item_unique');
            $table->unique(
                ['modulacion_item_id', 'colaborador_id'],
                'inspeccion_5s_item_conductor_unique'
            );
        });
    }
};
