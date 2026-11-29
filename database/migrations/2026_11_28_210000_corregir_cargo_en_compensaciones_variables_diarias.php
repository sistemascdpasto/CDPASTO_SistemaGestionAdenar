<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrige el campo `cargo` en compensaciones_variables_diarias usando
 * el cargo oficial de la tabla colaboradores (ej: "CONDUCTOR DE REPARTO" → "CONDUCTOR").
 *
 * Solo actualiza filas donde el cargo del colaborador existe y es diferente
 * al cargo almacenado actualmente en compensaciones_variables_diarias.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (
            ! Schema::hasTable('compensaciones_variables_diarias')
            || ! Schema::hasTable('colaboradores')
        ) {
            return;
        }

        DB::table('compensaciones_variables_diarias')
            ->select(['id', 'cedula', 'cargo'])
            ->whereNotNull('cedula')
            ->orderBy('id')
            ->chunkById(500, function ($compensaciones) {
                foreach ($compensaciones as $compensacion) {
                    $cedula = trim((string) $compensacion->cedula);

                    if ($cedula === '') {
                        continue;
                    }

                    $colaborador = DB::table('colaboradores')
                        ->select(['cargo'])
                        ->whereRaw('TRIM(cedula) = ?', [$cedula])
                        ->whereNotNull('cargo')
                        ->where('cargo', '!=', '')
                        ->first();

                    if (! $colaborador) {
                        continue;
                    }

                    $cargoOficial = mb_strtoupper(trim((string) $colaborador->cargo), 'UTF-8');
                    $cargoActual = mb_strtoupper(trim((string) $compensacion->cargo), 'UTF-8');

                    if ($cargoOficial !== '' && $cargoOficial !== $cargoActual) {
                        DB::table('compensaciones_variables_diarias')
                            ->where('id', $compensacion->id)
                            ->update(['cargo' => $cargoOficial]);
                    }
                }
            });
    }

    public function down(): void
    {
        // No se puede revertir sin conocer el valor anterior; se omite.
    }
};
