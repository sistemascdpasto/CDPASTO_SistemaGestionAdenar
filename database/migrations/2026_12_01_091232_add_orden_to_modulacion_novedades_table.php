<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modulacion_novedades', function (Blueprint $table) {
            $table->unsignedInteger('orden')->default(0);
            $table->index(['modulacion_id', 'orden']);
        });
    }

    public function down(): void
    {
        Schema::table('modulacion_novedades', function (Blueprint $table) {
            $table->dropIndex(['modulacion_id', 'orden']);
            $table->dropColumn('orden');
        });
    }
};
