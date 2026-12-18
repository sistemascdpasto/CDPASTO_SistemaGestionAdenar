<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'vehiculo_inspeccion_5s_evaluaciones_conductores';

    public function up(): void
    {
        // Reemplazada por vehiculo_inspeccion_5s_tripulantes.
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
