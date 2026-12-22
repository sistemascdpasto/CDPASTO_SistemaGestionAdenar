<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehiculo_inspeccion_5s_asignaciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspeccion_id')
                ->constrained('vehiculo_inspecciones_5s')
                ->cascadeOnDelete();
            $table->foreignId('colaborador_id')
                ->constrained('colaboradores')
                ->restrictOnDelete();
            $table->string('tipo', 20);
            $table->dateTime('asignado_en');
            $table->dateTime('reemplazado_en')->nullable();
            $table->foreignId('asignado_por')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
            $table->index(['inspeccion_id', 'asignado_en']);
            $table->index(['colaborador_id', 'asignado_en']);
        });

        Schema::create('vehiculo_inspeccion_5s_evaluaciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('asignacion_id')
                ->unique()
                ->constrained('vehiculo_inspeccion_5s_asignaciones')
                ->cascadeOnDelete();
            $table->string('estado', 20)->default('pendiente');
            $table->unsignedTinyInteger('puntaje')->nullable();
            $table->decimal('porcentaje', 5, 2)->nullable();
            $table->dateTime('fecha_realizacion')->nullable();
            $table->text('observaciones')->nullable();
            $table->string('firma_conductor')->nullable();
            $table->dateTime('firmado_conductor_at')->nullable();
            $table->string('firma_flota')->nullable();
            $table->dateTime('firmado_flota_at')->nullable();
            $table->foreignId('usuario_flota_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->decimal('kilometraje_actual', 12, 2)->nullable();
            $table->timestamps();
            $table->index('estado');
        });

        Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
            $table->foreignId('evaluacion_id')
                ->nullable()
                ->after('inspeccion_id')
                ->constrained('vehiculo_inspeccion_5s_evaluaciones')
                ->cascadeOnDelete();
        });

        Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
            $table->dropUnique('5s_respuesta_inspec_criterio_unique');
            $table->unique(['evaluacion_id', 'criterio_id'], '5s_respuesta_evaluacion_criterio_unique');
        });

        Schema::table('vehiculo_inspeccion_5s_evidencias', function (Blueprint $table): void {
            $table->foreignId('evaluacion_id')
                ->nullable()
                ->after('inspeccion_id')
                ->constrained('vehiculo_inspeccion_5s_evaluaciones')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vehiculo_inspeccion_5s_evidencias', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('evaluacion_id');
        });

        Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
            $table->dropUnique('5s_respuesta_evaluacion_criterio_unique');
            $table->unique(['inspeccion_id', 'criterio_id'], '5s_respuesta_inspec_criterio_unique');
            $table->dropConstrainedForeignId('evaluacion_id');
        });

        Schema::dropIfExists('vehiculo_inspeccion_5s_evaluaciones');
        Schema::dropIfExists('vehiculo_inspeccion_5s_asignaciones');
    }
};
