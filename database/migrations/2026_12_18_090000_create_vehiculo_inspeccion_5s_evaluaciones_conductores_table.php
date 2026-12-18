<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'vehiculo_inspeccion_5s_evaluaciones_conductores';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            $requiredColumns = [
                'id',
                'vehiculo_inspeccion_5s_id',
                'colaborador_id',
                'colaborador_nombres',
                'colaborador_cedula',
                'responsable_id',
                'criterios',
                'created_at',
                'updated_at',
            ];
            $missingColumns = array_values(array_filter(
                $requiredColumns,
                fn (string $column): bool => ! Schema::hasColumn(self::TABLE, $column)
            ));

            if (
                $missingColumns !== []
                || ! Schema::hasIndex(
                    self::TABLE,
                    ['vehiculo_inspeccion_5s_id', 'colaborador_id'],
                    'unique'
                )
            ) {
                throw new RuntimeException(sprintf(
                    'The existing %s table is incomplete. Missing columns: %s; expected unique index on vehiculo_inspeccion_5s_id and colaborador_id.',
                    self::TABLE,
                    $missingColumns === [] ? 'none' : implode(', ', $missingColumns)
                ));
            }

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table): void {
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
        Schema::dropIfExists(self::TABLE);
    }
};
