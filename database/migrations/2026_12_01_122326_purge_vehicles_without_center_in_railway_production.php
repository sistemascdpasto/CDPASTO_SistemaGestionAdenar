<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TARGET_PUBLIC_DOMAIN = 'sistemagestionadenar.up.railway.app';

    public function up(): void
    {
        if (! $this->isTargetRailwayProduction()) {
            return;
        }

        DB::transaction(function () {
            $vehiculos = DB::table('vehiculos')
                ->where(fn ($query) => $query
                    ->whereNull('centro')
                    ->orWhereRaw('TRIM(centro) = ?', ['']))
                ->lockForUpdate()
                ->get(['id', 'placa']);

            if ($vehiculos->isEmpty()) {
                return;
            }

            $ids = $vehiculos->pluck('id')->all();
            $placas = $vehiculos->pluck('placa')->all();
            $tablasReferenciadas = [];

            foreach ([
                'cinco_porques' => 'vehiculo_id',
                'medicion_tiempos_inventario' => 'vehiculo_id',
                'revisiones_aleatorias' => 'vehiculo_id',
                'vehiculo_documentos' => 'vehiculo_id',
                'vehiculo_disponibilidad_historial' => 'vehiculo_id',
            ] as $tabla => $columna) {
                if (Schema::hasTable($tabla) && DB::table($tabla)->whereIn($columna, $ids)->exists()) {
                    $tablasReferenciadas[] = $tabla;
                }
            }

            if (Schema::hasTable('actas_taller')
                && DB::table('actas_taller')->whereIn('placa', $placas)->exists()) {
                $tablasReferenciadas[] = 'actas_taller';
            }

            if ($tablasReferenciadas !== []) {
                $candidatos = $vehiculos
                    ->map(fn ($vehiculo) => "{$vehiculo->id}:{$vehiculo->placa}")
                    ->implode(', ');

                throw new RuntimeException(
                    "No se eliminaron vehículos sin centro ({$candidatos}) porque tienen registros relacionados en: "
                    .implode(', ', $tablasReferenciadas).'.'
                );
            }

            $eliminados = DB::table('vehiculos')
                ->whereIn('id', $ids)
                ->where(fn ($query) => $query
                    ->whereNull('centro')
                    ->orWhereRaw('TRIM(centro) = ?', ['']))
                ->delete();

            Log::info('Limpieza de vehículos de prueba sin centro ejecutada en Railway.', [
                'cantidad' => $eliminados,
                'vehiculo_ids' => $vehiculos->pluck('id')->all(),
            ]);
        });
    }

    public function down(): void
    {
        if ($this->isTargetRailwayProduction()) {
            throw new LogicException(
                'Esta migración elimina datos y no puede revertirse. Restaura desde una copia de seguridad o crea una migración correctiva.'
            );
        }
    }

    private function isTargetRailwayProduction(): bool
    {
        $projectId = getenv('RAILWAY_PROJECT_ID');
        $environmentName = getenv('RAILWAY_ENVIRONMENT_NAME');

        if (! $projectId || $environmentName !== 'production') {
            return false;
        }

        if (! app()->environment('production')
            || getenv('RAILWAY_PUBLIC_DOMAIN') !== self::TARGET_PUBLIC_DOMAIN) {
            throw new RuntimeException(
                'Limpieza cancelada: la migración solo puede ejecutarse en la producción Railway de ADENAR.'
            );
        }

        return true;
    }
};
