<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->boolean('ausentismo_manualizado')->default(false)->after('ausentismo_ok');
            $table->text('ausentismo_observacion')->nullable()->after('ausentismo_manualizado');
        });
    }

    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table) {
            $table->dropColumn(['ausentismo_manualizado', 'ausentismo_observacion']);
        });
    }
};
