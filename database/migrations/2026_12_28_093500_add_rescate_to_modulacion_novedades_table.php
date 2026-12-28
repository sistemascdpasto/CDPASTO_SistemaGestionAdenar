<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('modulacion_novedades', 'rescate')) {
            Schema::table('modulacion_novedades', function (Blueprint $table): void {
                $table->boolean('rescate')->default(false)->after('fijo');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('modulacion_novedades', 'rescate')) {
            Schema::table('modulacion_novedades', function (Blueprint $table): void {
                $table->dropColumn('rescate');
            });
        }
    }
};
