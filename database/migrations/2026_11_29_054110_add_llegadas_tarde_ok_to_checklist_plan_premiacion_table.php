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
            $table->boolean('ausentismo_uc_ok')->default(true);
            $table->boolean('llegadas_tarde_ok')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->dropColumn(['ausentismo_uc_ok', 'llegadas_tarde_ok']);
        });
    }
};
