<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehiculo_inspeccion_5s_evaluaciones_conductores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vehiculo_inspeccion_5s_id')
                ->constrained('vehiculo_inspecciones_5s')
                ->cascadeOnDelete();
            $table->foreignId('colaborador_id')
                ->nullable()
                ->constrained('colaboradores')
                ->nullOnDelete();
            $table->string('colaborador_nombres');
            $table->string('colaborador_cedula', 50)->nullable();
            $table->foreignId('responsable_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->json('criterios');
            $table->timestamps();

            $table->unique(
                ['vehiculo_inspeccion_5s_id', 'colaborador_id'],
                'inspeccion_5s_conductor_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_inspeccion_5s_evaluaciones_conductores');
    }
};
