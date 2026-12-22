<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table): void {
            $table->boolean('novedades_ok')->nullable()->after('cl_post');
        });
    }

    public function down(): void
    {
        Schema::table('checklist_plan_premiacion', function (Blueprint $table): void {
            $table->dropColumn('novedades_ok');
        });
    }
};
