<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la columna `area` a la tabla `cargos` para indicar si el cargo
 * pertenece al área Operativa o Administrativa.
 * Nullable para no romper los cargos ya existentes que aún no tengan área asignada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cargos', function (Blueprint $table) {
            $table->string('area', 50)->nullable()->after('nombre');
        });
    }

    public function down(): void
    {
        Schema::table('cargos', function (Blueprint $table) {
            $table->dropColumn('area');
        });
    }
};
