<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('actas_taller', function (Blueprint $table) {
            $table->foreignId('vehiculo_id')
                ->nullable()
                ->after('id')
                ->constrained('vehiculos')
                ->restrictOnDelete();
        });

        DB::table('actas_taller')
            ->whereNull('vehiculo_id')
            ->orderBy('id')
            ->chunkById(200, function ($actas): void {
                foreach ($actas as $acta) {
                    $vehiculoId = DB::table('vehiculos')
                        ->where('placa', $acta->placa)
                        ->value('id');

                    if ($vehiculoId !== null) {
                        DB::table('actas_taller')
                            ->where('id', $acta->id)
                            ->update(['vehiculo_id' => $vehiculoId]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('actas_taller', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehiculo_id');
        });
    }
};
