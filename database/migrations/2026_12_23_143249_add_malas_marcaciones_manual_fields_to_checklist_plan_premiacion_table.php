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
            $table->boolean('malas_marcaciones_ok')->nullable()->after('dpo_observacion');
            $table->text('malas_marcaciones_observacion')->nullable()->after('malas_marcaciones_ok');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->dropColumn(['malas_marcaciones_ok', 'malas_marcaciones_observacion']);
        });
    }
};
