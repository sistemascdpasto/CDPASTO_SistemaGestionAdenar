<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Garantiza que la tabla vehiculo_inspeccion_5s_criterios exista.
 *
 * Esta migración es idempotente: si la tabla ya existe, no hace nada.
 * Resuelve el caso en que la migración 2026_12_10_100000 quedó registrada
 * en la tabla migrations pero falló antes de crear la tabla (por el nombre
 * demasiado largo del constraint FK en MySQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vehiculo_inspeccion_5s_criterios')) {
            return;
        }

        Schema::create('vehiculo_inspeccion_5s_criterios', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('vehiculo_inspeccion_5s_id');
            $table->foreign('vehiculo_inspeccion_5s_id', 'insp5s_criterios_insp_fk')
                ->references('id')
                ->on('vehiculo_inspecciones_5s')
                ->cascadeOnDelete();

            $table->string('criterio', 20);
            $table->boolean('resultado')->default(true);
            $table->text('accion_correctiva')->nullable();

            $table->unsignedBigInteger('responsable_id')->nullable();
            $table->foreign('responsable_id', 'insp5s_criterios_resp_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['vehiculo_inspeccion_5s_id', 'criterio'],
                'inspeccion_5s_criterio_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_inspeccion_5s_criterios');
    }
};
