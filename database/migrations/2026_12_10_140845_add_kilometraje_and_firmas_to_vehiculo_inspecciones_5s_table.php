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
            $table->unsignedInteger('kilometraje_actual')->nullable();
            $table->string('firma_conductor_path')->nullable();
            $table->string('nombre_firma_conductor')->nullable();
            $table->foreignId('firma_conductor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('firma_flota_path')->nullable();
            $table->string('nombre_firma_flota')->nullable();
            $table->foreignId('firma_flota_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table) {
            $table->dropForeign(['firma_conductor_user_id']);
            $table->dropForeign(['firma_flota_user_id']);
            $table->dropColumn([
                'kilometraje_actual',
                'firma_conductor_path',
                'nombre_firma_conductor',
                'firma_conductor_user_id',
                'firma_flota_path',
                'nombre_firma_flota',
                'firma_flota_user_id',
            ]);
        });
    }
};
