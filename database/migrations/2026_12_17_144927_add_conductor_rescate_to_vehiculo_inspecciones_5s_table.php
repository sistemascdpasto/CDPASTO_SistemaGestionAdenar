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
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table) {
            $table->foreignId('colaborador_rescate_id')
                ->nullable()
                ->after('colaborador_cedula')
                ->constrained('colaboradores')
                ->nullOnDelete();
            $table->string('colaborador_rescate_nombres')->nullable()->after('colaborador_rescate_id');
            $table->string('colaborador_rescate_cedula', 50)->nullable()->after('colaborador_rescate_nombres');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table) {
            $table->dropConstrainedForeignId('colaborador_rescate_id');
            $table->dropColumn(['colaborador_rescate_nombres', 'colaborador_rescate_cedula']);
        });
    }
};
