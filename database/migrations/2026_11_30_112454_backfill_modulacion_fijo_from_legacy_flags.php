<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('modulacion_novedades')
            ->where(fn ($query) => $query
                ->where('fijo_rescate', true)
                ->orWhere('fijo_taller', true))
            ->update(['fijo' => true]);
    }

    public function down(): void
    {
        // The legacy fixed types were merged into `fijo` and cannot be restored exactly.
    }
};
