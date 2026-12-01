
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use LogicException;

return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isTargetRailwayProduction()) {
            return;
        }

        DB::transaction(function () {

            // 1. Identificar TODOS los vehículos sin centro.
            $vehiculos = DB::table('vehiculos')
                ->where(function ($query) {
                    $query->whereNull('centro')
                        ->orWhereRaw("TRIM(centro) = ''");
                })
                ->lockForUpdate()
                ->get(['id', 'placa']);

            if ($vehiculos->isEmpty()) {
                Log::info('Limpieza de flota: no existen vehículos sin centro.');
                return;
            }

            $ids = $vehiculos->pluck('id')->all();

            $placas = $vehiculos->pluck('placa')
                ->filter()
                ->unique()
                ->values()
                ->all();

            // 2. Relaciones conocidas que pueden no tener FK.
            $relaciones = [
                'cinco_porques' => ['vehiculo_id'],
                'medicion_tiempos_inventario' => ['vehiculo_id'],
                'revisiones_aleatorias' => ['vehiculo_id'],
                'vehiculo_documentos' => ['vehiculo_id'],
                'vehiculo_disponibilidad_historial' => ['vehiculo_id'],
            ];

            // 3. Detectar todas las FK directas hacia vehiculos.
            $foreignKeys = DB::select("
                SELECT
                    TABLE_NAME AS tabla,
                    COLUMN_NAME AS columna,
                    REFERENCED_COLUMN_NAME AS columna_referenciada
                FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
                WHERE REFERENCED_TABLE_SCHEMA = DATABASE()
                  AND REFERENCED_TABLE_NAME = 'vehiculos'
            ");

            foreach ($foreignKeys as $fk) {
                $relaciones[$fk->tabla] ??= [];

                $relaciones[$fk->tabla][] = $fk->columna;
            }

            // 4. Eliminar relaciones directas.
            $eliminadosPorTabla = [];

            foreach ($relaciones as $tabla => $columnas) {

                if (! Schema::hasTable($tabla)) {
                    continue;
                }

                foreach (array_unique($columnas) as $columna) {

                    if (! Schema::hasColumn($tabla, $columna)) {
                        continue;
                    }

                    $cantidad = DB::table($tabla)
                        ->whereIn($columna, $ids)
                        ->delete();

                    if ($cantidad > 0) {
                        $eliminadosPorTabla[$tabla] =
                            ($eliminadosPorTabla[$tabla] ?? 0) + $cantidad;
                    }
                }
            }

            // 5. Actas de taller relacionadas por placa.
            // No tocar placas que también pertenezcan a vehículos
            // que sí tienen centro asignado.

            if (
                Schema::hasTable('actas_taller')
                && Schema::hasColumn('actas_taller', 'placa')
                && ! empty($placas)
            ) {
                $placasExclusivas = DB::table('vehiculos')
                    ->whereNotIn('id', $ids)
                    ->whereIn('placa', $placas)
                    ->pluck('placa')
                    ->all();

                $placasAEliminar = array_values(
                    array_diff($placas, $placasExclusivas)
                );

                if (! empty($placasAEliminar)) {
                    $cantidad = DB::table('actas_taller')
                        ->whereIn('placa', $placasAEliminar)
                        ->delete();

                    $eliminadosPorTabla['actas_taller'] = $cantidad;
                }
            }

            // 6. Verificar que no existan otras FK directas
            // con registros pendientes.

            foreach ($foreignKeys as $fk) {

                if (! Schema::hasTable($fk->tabla)) {
                    continue;
                }

                $pendientes = DB::table($fk->tabla)
                    ->whereIn($fk->columna, $ids)
                    ->exists();

                if ($pendientes) {
                    throw new RuntimeException(
                        "Quedaron registros pendientes en {$fk->tabla}. "
                        . "Se cancela la eliminación."
                    );
                }
            }

            // 7. Eliminar los vehículos sin centro.
            $eliminados = DB::table('vehiculos')
                ->whereIn('id', $ids)
                ->where(function ($query) {
                    $query->whereNull('centro')
                        ->orWhereRaw("TRIM(centro) = ''");
                })
                ->delete();

            if ($eliminados !== count($ids)) {
                throw new RuntimeException(
                    'No se pudieron eliminar todos los vehículos. '
                    . 'La transacción será revertida.'
                );
            }

            // 8. Registrar el resultado.
            Log::warning('Limpieza de vehículos sin centro completada.', [
                'vehiculos_eliminados' => $eliminados,
                'ids' => $ids,
                'placas' => $placas,
                'registros_eliminados' => $eliminadosPorTabla,
                'fecha' => now()->toDateTimeString(),
            ]);
        });
    }

    public function down(): void
    {
        throw new LogicException(
            'Esta migración elimina información permanentemente. '
            . 'La recuperación requiere una copia de seguridad.'
        );
    }

    private function isTargetRailwayProduction(): bool
    {
        return getenv('RAILWAY_PROJECT_ID') !== false
            && getenv('RAILWAY_PROJECT_ID') !== ''
            && getenv('RAILWAY_ENVIRONMENT_NAME') === 'production';
    }
};
