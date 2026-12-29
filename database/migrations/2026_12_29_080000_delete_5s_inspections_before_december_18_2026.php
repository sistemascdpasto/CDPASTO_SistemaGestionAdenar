<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'vehiculo_inspecciones_5s';
    private const FECHA_MINIMA = '2026-12-18';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        DB::table(self::TABLE)
            ->where('fecha', '<', self::FECHA_MINIMA)
            ->delete();
    }

    public function down(): void
    {
        throw new RuntimeException(
            'Las inspecciones 5S anteriores al 18 de diciembre de 2026 se eliminaron permanentemente.'
        );
    }
};
