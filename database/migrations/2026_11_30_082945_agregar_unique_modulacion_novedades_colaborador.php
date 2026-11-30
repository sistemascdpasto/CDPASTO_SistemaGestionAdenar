<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('modulacion_novedades')) {
            return;
        }

        Schema::table('modulacion_novedades', function (Blueprint $table) {
            $table->unique(
                ['modulacion_id', 'colaborador_id'],
                'modulacion_novedades_modulacion_colaborador_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('modulacion_novedades', function (Blueprint $table) {
            $table->dropUnique('modulacion_novedades_modulacion_colaborador_unique');
        });
    }
};
