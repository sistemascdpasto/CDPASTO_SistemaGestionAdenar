<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('modulacion_items', 'placa_adicional')) {
            Schema::table('modulacion_items', function (Blueprint $table) {
                $table->string('placa_adicional')->nullable()->after('placa');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('modulacion_items', 'placa_adicional')) {
            Schema::table('modulacion_items', function (Blueprint $table) {
                $table->dropColumn('placa_adicional');
            });
        }
    }
};
