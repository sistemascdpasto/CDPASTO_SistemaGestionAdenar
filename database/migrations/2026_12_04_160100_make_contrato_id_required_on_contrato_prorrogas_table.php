<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->dropForeign(['contrato_id']);
            $table->foreignId('contrato_id')->nullable(false)->change();
            $table->foreign('contrato_id')
                ->references('id')
                ->on('colaborador_contratos')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->dropForeign(['contrato_id']);
            $table->foreignId('contrato_id')->nullable()->change();
            $table->foreign('contrato_id')
                ->references('id')
                ->on('colaborador_contratos')
                ->nullOnDelete();
        });
    }
};
