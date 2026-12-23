<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->dropContratoForeignKeyIfExists();

        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->foreignId('contrato_id')->nullable(false)->change();
        });

        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->foreign('contrato_id')
                ->references('id')
                ->on('colaborador_contratos')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $this->dropContratoForeignKeyIfExists();

        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->foreignId('contrato_id')->nullable()->change();
        });

        Schema::table('contrato_prorrogas', function (Blueprint $table): void {
            $table->foreign('contrato_id')
                ->references('id')
                ->on('colaborador_contratos')
                ->nullOnDelete();
        });
    }

    private function dropContratoForeignKeyIfExists(): void
    {
        foreach (Schema::getForeignKeys('contrato_prorrogas') as $foreignKey) {
            if (($foreignKey['columns'] ?? []) !== ['contrato_id']) {
                continue;
            }

            Schema::table('contrato_prorrogas', function (Blueprint $table) use ($foreignKey): void {
                $table->dropForeign($foreignKey['columns']);
            });
        }
    }
};
