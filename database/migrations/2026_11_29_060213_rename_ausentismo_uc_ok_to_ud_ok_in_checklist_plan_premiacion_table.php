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
            $table->renameColumn('ausentismo_uc_ok', 'ausentismo_ud_ok');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->renameColumn('ausentismo_ud_ok', 'ausentismo_uc_ok');
        });
    }
};
