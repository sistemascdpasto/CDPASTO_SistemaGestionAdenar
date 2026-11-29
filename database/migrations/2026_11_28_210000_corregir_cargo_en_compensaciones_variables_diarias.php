<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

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
        DB::statement("
            UPDATE compensaciones_variables_diarias cvd
            INNER JOIN colaboradores col
                ON TRIM(cvd.cedula) = TRIM(col.cedula)
            SET cvd.cargo = UPPER(TRIM(col.cargo))
            WHERE col.cargo IS NOT NULL
              AND col.cargo != ''
              AND UPPER(TRIM(col.cargo)) != UPPER(TRIM(COALESCE(cvd.cargo, '')))
        ");
    }

    public function down(): void
    {
        // No se puede revertir sin conocer el valor anterior; se omite.
    }
};
