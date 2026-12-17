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
        Schema::table('revision_novedades', function (Blueprint $table) {
            $table->string('modo_producto')->default('catalogo')->after('producto');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('revision_novedades', function (Blueprint $table) {
            $table->dropColumn('modo_producto');
        });
    }
};
