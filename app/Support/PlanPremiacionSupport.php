<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

final class PlanPremiacionSupport
{
    public const PUNTAJE_COMPONENTE_FLOTA = 3.75;

    public static function monthExpression(): Closure
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        return fn (string $column) => $isSqlite
            ? DB::raw("cast(strftime('%m', {$column}) as integer)")
            : DB::raw("MONTH({$column})");
    }

    public static function normalizeKey(mixed $value): string
    {
        $text = mb_strtoupper(trim((string) $value), 'UTF-8');
        $text = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú', 'Ü', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'U', 'N'], $text);

        return preg_replace('/[^A-Z0-9]/', '', $text) ?? '';
    }

    public static function isConductor(mixed $cargo): bool
    {
        return str_contains(self::normalizeKey($cargo), 'CONDUCTOR');
    }
}
