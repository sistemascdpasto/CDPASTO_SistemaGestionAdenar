<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sac')
            || ! Schema::hasColumn('sac', 'modulacion_id')
            || ! Schema::hasColumn('sac', 'modulacion_item_id')) {
            return;
        }

        $itemsPorPeriodoYDocumento = [];

        DB::table('sac')
            ->whereNull('modulacion_id')
            ->whereNotNull('documento_transporte')
            ->orderBy('id')
            ->chunkById(200, function ($casos) use (&$itemsPorPeriodoYDocumento): void {
                foreach ($casos as $caso) {
                    $documento = $this->normalizarDocumento($caso->documento_transporte);
                    $periodo = $this->periodo($caso->mes, $caso->anio, $caso->fecha);

                    if ($documento === '' || $periodo === null) {
                        continue;
                    }

                    [$mes, $anio] = $periodo;
                    $clavePeriodo = "{$anio}-{$mes}";

                    if (! array_key_exists($clavePeriodo, $itemsPorPeriodoYDocumento)) {
                        $items = DB::table('modulacion_items as items')
                            ->join('modulaciones', 'modulaciones.id', '=', 'items.modulacion_id')
                            ->whereMonth('modulaciones.fecha', $mes)
                            ->whereYear('modulaciones.fecha', $anio)
                            ->get(['items.id', 'items.modulacion_id', 'items.doc_tras']);

                        $itemsPorDocumento = [];
                        foreach ($items as $item) {
                            $documentoItem = $this->normalizarDocumento($item->doc_tras);
                            if ($documentoItem !== '') {
                                $itemsPorDocumento[$documentoItem][] = $item;
                            }
                        }

                        $itemsPorPeriodoYDocumento[$clavePeriodo] = $itemsPorDocumento;
                    }

                    $coincidencias = $itemsPorPeriodoYDocumento[$clavePeriodo][$documento] ?? [];
                    $modulaciones = array_unique(array_map(
                        static fn (object $item): int => (int) $item->modulacion_id,
                        $coincidencias
                    ));

                    if (count($modulaciones) !== 1) {
                        continue;
                    }

                    DB::table('sac')
                        ->where('id', $caso->id)
                        ->update([
                            'modulacion_id' => reset($modulaciones),
                            'modulacion_item_id' => count($coincidencias) === 1
                                ? (int) $coincidencias[0]->id
                                : null,
                        ]);
                }
            });
    }

    public function down(): void
    {
        // Keep derived references; they remain valid if the schema migration is rolled back.
    }

    /**
     * @return array{int, int}|null
     */
    private function periodo(?string $mes, ?string $anio, ?string $fecha): ?array
    {
        $mesNumero = filter_var($mes, FILTER_VALIDATE_INT);
        $anioNumero = filter_var($anio, FILTER_VALIDATE_INT);

        if ($mesNumero === false || $mesNumero < 1 || $mesNumero > 12
            || $anioNumero === false || $anioNumero < 2000) {
            if ($fecha === null) {
                return null;
            }

            $fecha = substr($fecha, 0, 10);
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
                return null;
            }

            $anioNumero = (int) substr($fecha, 0, 4);
            $mesNumero = (int) substr($fecha, 5, 2);
        }

        return [$mesNumero, $anioNumero];
    }

    private function normalizarDocumento(?string $documento): string
    {
        $texto = mb_strtoupper(trim((string) $documento), 'UTF-8');
        $texto = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú', 'Ü', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'U', 'N'], $texto);

        return preg_replace('/[^A-Z0-9]/', '', $texto) ?? '';
    }
};
