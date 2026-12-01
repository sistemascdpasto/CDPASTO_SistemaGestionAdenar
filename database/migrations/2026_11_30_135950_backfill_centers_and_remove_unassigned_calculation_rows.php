<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->backfillEventCenters();
        $this->removeInvalidEventRows();
        $this->backfillCompensationCenters();
        $this->removeInvalidCompensationRows();
    }

    public function down(): void
    {
        // Historical deletions and inferred centers cannot be safely reversed.
    }

    private function backfillEventCenters(): void
    {
        $centroPlaneado = "COALESCE(NULLIF(UPPER(TRIM(modulaciones.centro)), ''), NULLIF(UPPER(TRIM(vehiculos.centro)), ''))";

        $matches = DB::table('eventos_tripulacion as eventos')
            ->join('modulacion_items as items', function ($join) {
                $join->whereRaw('UPPER(TRIM(items.placa)) = UPPER(TRIM(eventos.placa))');
            })
            ->join('modulaciones', 'modulaciones.id', '=', 'items.modulacion_id')
            ->leftJoin('vehiculos', function ($join) {
                $join->on(DB::raw('UPPER(TRIM(vehiculos.placa))'), '=', DB::raw('UPPER(TRIM(items.placa))'));
                $join->whereNull('vehiculos.deleted_at');
            })
            ->whereNull('modulaciones.deleted_at')
            ->whereRaw('DATE(modulaciones.fecha) = DATE(eventos.fecha)')
            ->whereRaw("{$centroPlaneado} IN ('UC', 'UD')")
            ->select('eventos.id as registro_id')
            ->selectRaw("MIN({$centroPlaneado}) as centro")
            ->groupBy('eventos.id')
            ->havingRaw("COUNT(DISTINCT {$centroPlaneado}) = 1")
            ->orderBy('eventos.id');

        $this->actualizarCentros('eventos_tripulacion', $matches);
    }

    private function backfillCompensationCenters(): void
    {
        $matches = DB::table('compensaciones_variables_diarias as compensaciones')
            ->join('eventos_tripulacion as eventos', function ($join) {
                $join->on('eventos.documento', '=', 'compensaciones.cedula')
                    ->whereRaw('DATE(eventos.fecha) = DATE(compensaciones.fecha)')
                    ->whereRaw('UPPER(TRIM(eventos.placa)) = UPPER(TRIM(compensaciones.placa))');
            })
            ->whereIn('eventos.centro', ['UC', 'UD'])
            ->select('compensaciones.id as registro_id')
            ->selectRaw('MIN(eventos.centro) as centro')
            ->groupBy('compensaciones.id')
            ->havingRaw('COUNT(DISTINCT eventos.centro) = 1')
            ->orderBy('compensaciones.id');

        $this->actualizarCentros('compensaciones_variables_diarias', $matches);
    }

    private function actualizarCentros(string $tabla, $matches): void
    {
        $matches->chunk(500, function ($registros) use ($tabla) {
            if ($registros->isEmpty()) {
                return;
            }

            $casos = [];
            $ids = [];
            $bindings = [];

            foreach ($registros as $registro) {
                $casos[] = 'WHEN ? THEN ?';
                $bindings[] = (int) $registro->registro_id;
                $bindings[] = $registro->centro;
                $ids[] = (int) $registro->registro_id;
            }

            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $sql = "UPDATE {$tabla} SET centro = CASE id " . implode(' ', $casos)
                . " ELSE centro END WHERE id IN ({$placeholders})";

            DB::update($sql, array_merge($bindings, $ids));
        });
    }

    private function removeInvalidEventRows(): void
    {
        DB::table('eventos_tripulacion')
            ->where(fn ($query) => $query
                ->whereNull('centro')
                ->orWhereNotIn('centro', ['UC', 'UD'])
                ->orWhereNull('documento')
                ->orWhereNotIn('documento', $this->colaboradoresOperativos()))
            ->delete();
    }

    private function removeInvalidCompensationRows(): void
    {
        DB::table('compensaciones_variables_diarias')
            ->where(fn ($query) => $query
                ->whereNull('centro')
                ->orWhereNotIn('centro', ['UC', 'UD'])
                ->orWhereNull('cedula')
                ->orWhere('cedula', '')
                ->orWhereNotIn('cedula', $this->colaboradoresOperativos()))
            ->delete();
    }

    private function colaboradoresOperativos(): Builder
    {
        return DB::table('colaboradores')
            ->select('cedula')
            ->whereNotNull('cedula')
            ->where('cedula', '!=', '')
            ->whereNull('deleted_at')
            ->whereRaw("UPPER(TRIM(COALESCE(area, ''))) = ?", ['OPERATIVA']);
    }
};
