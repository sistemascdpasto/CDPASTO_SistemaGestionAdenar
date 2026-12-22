<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculo_inspeccion_5s_asignaciones')) {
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
                $table->index(['inspeccion_id', 'asignado_en'], '5s_asignacion_inspeccion_fecha_idx');
                $table->index(['colaborador_id', 'asignado_en'], '5s_asignacion_colaborador_fecha_idx');
            });
        }

        if (! Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones')) {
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
        }

        $this->ensureEvaluationColumn('vehiculo_inspeccion_5s_respuestas');
        $this->ensureEvaluationColumn('vehiculo_inspeccion_5s_evidencias');
        $this->ensureRespuestaInspectionIndex();

        if (Schema::hasIndex('vehiculo_inspeccion_5s_respuestas', '5s_respuesta_inspec_criterio_unique', 'unique')) {
            Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
                $table->dropUnique('5s_respuesta_inspec_criterio_unique');
            });
        }

        if (! Schema::hasIndex('vehiculo_inspeccion_5s_respuestas', '5s_respuesta_evaluacion_criterio_unique', 'unique')) {
            Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
                $table->unique(['evaluacion_id', 'criterio_id'], '5s_respuesta_evaluacion_criterio_unique');
            });
        }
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

    private function ensureRespuestaInspectionIndex(): void
    {
        $hasAlternativeIndex = collect(Schema::getIndexes('vehiculo_inspeccion_5s_respuestas'))
            ->contains(fn (array $index): bool => ($index['columns'][0] ?? null) === 'inspeccion_id'
                && ! ($index['unique'] && $index['columns'] === ['inspeccion_id', 'criterio_id']));

        if (! $hasAlternativeIndex) {
            Schema::table('vehiculo_inspeccion_5s_respuestas', function (Blueprint $table): void {
                $table->index('inspeccion_id', '5s_respuesta_inspeccion_fk_idx');
            });
        }
    }

    private function ensureEvaluationColumn(string $tableName): void
    {
        if (! Schema::hasColumn($tableName, 'evaluacion_id')) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('evaluacion_id')
                    ->nullable()
                    ->after('inspeccion_id');
            });
        }

        $foreignKeyExists = collect(Schema::getForeignKeys($tableName))->contains(
            fn (array $foreignKey): bool => $foreignKey['columns'] === ['evaluacion_id']
                && $foreignKey['foreign_table'] === 'vehiculo_inspeccion_5s_evaluaciones'
        );

        if (! $foreignKeyExists) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreign('evaluacion_id')
                    ->references('id')
                    ->on('vehiculo_inspeccion_5s_evaluaciones')
                    ->cascadeOnDelete();
            });
        }
    }
};
