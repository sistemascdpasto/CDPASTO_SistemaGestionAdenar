<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Elimina las 8 columnas de documentos legacy de la tabla colaboradores.
 *
 * El backfill hacia colaborador_documentos y el traslado de archivos a
 * private ya se ejecutaron en producción. Esta migración simplemente
 * elimina las columnas ya vacías.
 */
return new class extends Migration
{
    private const COLUMNAS = [
        'documento_cedula',
        'documento_licencia_conduccion',
        'documento_carnet_manejo_defensivo',
        'documento_certificado_manejo_defensivo',
        'documento_carnet_ingreso_cd',
        'documento_simit',
        'documento_examen_medico_ocupacional',
        'documento_recordatorio_vehiculo_licencia_conduccion',
    ];

    public function up(): void
    {
        // Guarda de seguridad: si aún hay valores en alguna columna, abortar.
        foreach (self::COLUMNAS as $columna) {
            if (! Schema::hasColumn('colaboradores', $columna)) {
                continue;
            }

            $conValor = DB::table('colaboradores')
                ->whereNotNull($columna)
                ->where($columna, '!=', '')
                ->exists();

            if ($conValor) {
                throw new \RuntimeException(
                    "La columna '{$columna}' aún tiene valores; el backfill a colaborador_documentos no se completó."
                );
            }
        }

        Schema::table('colaboradores', function (Blueprint $table): void {
            $columnas = array_filter(self::COLUMNAS, fn ($c) => Schema::hasColumn('colaboradores', $c));
            if ($columnas !== []) {
                $table->dropColumn(array_values($columnas));
            }
        });
    }

    public function down(): void
    {
        Schema::table('colaboradores', function (Blueprint $table): void {
            foreach (self::COLUMNAS as $columna) {
                if (! Schema::hasColumn('colaboradores', $columna)) {
                    $table->string($columna)->nullable();
                }
            }
        });
    }
};
