<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (['colaboradores', 'cargos', 'colaborador_cargos', 'colaborador_contratos'] as $tabla) {
                if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, 'area')) {
                    DB::table($tabla)
                        ->whereNotNull('area')
                        ->update(['area' => DB::raw("NULLIF(UPPER(TRIM(area)), '')")]);
                }
            }

            if (! Schema::hasTable('opciones_catalogo')) {
                return;
            }

            $opciones = DB::table('opciones_catalogo')
                ->where('categoria', 'area')
                ->orderBy('id')
                ->get(['id', 'nombre', 'es_personalizado']);

            $grupos = $opciones->groupBy(
                fn ($opcion) => mb_strtoupper(trim($opcion->nombre), 'UTF-8'),
            );

            foreach ($grupos as $nombre => $duplicados) {
                if ($nombre === '') {
                    DB::table('opciones_catalogo')->whereIn('id', $duplicados->pluck('id'))->delete();

                    continue;
                }

                $principal = $duplicados
                    ->sortBy(fn ($opcion) => (bool) $opcion->es_personalizado)
                    ->first();

                DB::table('opciones_catalogo')
                    ->whereIn('id', $duplicados->pluck('id')->reject(fn ($id) => $id === $principal->id))
                    ->delete();

                DB::table('opciones_catalogo')
                    ->where('id', $principal->id)
                    ->update(['nombre' => $nombre, 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        // Case normalization and duplicate removal cannot be safely reversed.
    }
};
