<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('checklist_plan_premiacion')
            ->where('ausentismo_ok', false)
            ->update(['ausentismo_manualizado' => true]);
    }

    public function down(): void
    {
        DB::table('checklist_plan_premiacion')
            ->update(['ausentismo_manualizado' => false]);
    }
};
