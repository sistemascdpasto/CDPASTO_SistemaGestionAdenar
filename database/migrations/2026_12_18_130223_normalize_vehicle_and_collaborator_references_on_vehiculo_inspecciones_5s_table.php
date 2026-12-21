<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $table = 'vehiculo_inspecciones_5s';

        if (! Schema::hasTable($table)) {
            return;
        }

        if (! Schema::hasColumn($table, 'vehiculo_id')) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->foreignId('vehiculo_id')
                    ->nullable()
                    ->constrained('vehiculos')
                    ->restrictOnDelete();
            });
        }

        if (Schema::hasColumn($table, 'placa')) {
            DB::table($table)
                ->whereNull('vehiculo_id')
                ->orderBy('id')
                ->chunkById(200, function ($inspecciones) use ($table): void {
                    foreach ($inspecciones as $inspeccion) {
                        $vehiculoId = DB::table('vehiculos')
                            ->whereRaw('UPPER(TRIM(placa)) = ?', [strtoupper(trim((string) $inspeccion->placa))])
                            ->value('id');

                        if ($vehiculoId !== null) {
                            DB::table($table)
                                ->where('id', $inspeccion->id)
                                ->update(['vehiculo_id' => $vehiculoId]);
                        }
                    }
                });
        }

        $inspeccionesSinVehiculo = DB::table($table)->whereNull('vehiculo_id')->count();
        if ($inspeccionesSinVehiculo > 0) {
            throw new RuntimeException(
                "No se puede normalizar inspecciones 5S: {$inspeccionesSinVehiculo} registro(s) no tienen un vehículo asociado. Registre los vehículos faltantes y vuelva a ejecutar la migración."
            );
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->foreignId('vehiculo_id')->nullable(false)->change();
        });

        $columnasDuplicadas = array_values(array_filter(
            ['placa', 'colaborador_nombres', 'colaborador_cedula'],
            fn (string $columna): bool => Schema::hasColumn($table, $columna)
        ));

        if ($columnasDuplicadas !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($columnasDuplicadas): void {
                $blueprint->dropColumn($columnasDuplicadas);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $table = 'vehiculo_inspecciones_5s';

        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->string('placa', 20)->nullable();
            $blueprint->string('colaborador_nombres', 255)->nullable();
            $blueprint->string('colaborador_cedula', 50)->nullable();
        });

        DB::table($table)
            ->orderBy('id')
            ->chunkById(200, function ($inspecciones) use ($table): void {
                foreach ($inspecciones as $inspeccion) {
                    $placa = DB::table('vehiculos')->where('id', $inspeccion->vehiculo_id)->value('placa');
                    $colaborador = DB::table('colaboradores')->where('id', $inspeccion->colaborador_id)
                        ->first(['nombres', 'apellidos', 'cedula']);

                    DB::table($table)->where('id', $inspeccion->id)->update([
                        'placa' => $placa,
                        'colaborador_nombres' => $colaborador
                            ? trim("{$colaborador->nombres} {$colaborador->apellidos}")
                            : null,
                        'colaborador_cedula' => $colaborador?->cedula,
                    ]);
                }
            });
    }
};
