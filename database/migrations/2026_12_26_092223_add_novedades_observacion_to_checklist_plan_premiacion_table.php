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
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->text('novedades_observacion')->nullable()->after('novedades_ok');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->dropColumn('novedades_observacion');
        });
    }
};
