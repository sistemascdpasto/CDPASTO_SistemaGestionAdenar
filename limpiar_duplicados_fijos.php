<?php
define('LARAVEL_START', microtime(true));
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use Illuminate\Support\Facades\DB;

// Encontrar grupos duplicados por (modulacion_id, colaborador_id)
$dups = DB::select("
    SELECT modulacion_id, colaborador_id, cedula, COUNT(*) as cnt
    FROM modulacion_novedades
    WHERE deleted_at IS NULL
    GROUP BY modulacion_id, colaborador_id, cedula
    HAVING cnt > 1
");

echo count($dups) . " grupos con duplicados\n";

$eliminados = 0;

foreach ($dups as $dup) {
    // Obtener todos los IDs del grupo, ordenados por id asc (conservar el primero)
    $ids = DB::table('modulacion_novedades')
        ->where('modulacion_id', $dup->modulacion_id)
        ->where(function ($q) use ($dup) {
            if ($dup->colaborador_id) {
                $q->where('colaborador_id', $dup->colaborador_id);
            } else {
                $q->whereNull('colaborador_id')->where('cedula', $dup->cedula);
            }
        })
        ->whereNull('deleted_at')
        ->orderBy('id', 'asc')
        ->pluck('id')
        ->toArray();

    // Conservar el primero, eliminar el resto
    $conservar = array_shift($ids);
    if (!empty($ids)) {
        DB::table('modulacion_novedades')->whereIn('id', $ids)->delete();
        $eliminados += count($ids);
    }
}

echo "Eliminadas $eliminados filas duplicadas\n";
echo "Listo.\n";
