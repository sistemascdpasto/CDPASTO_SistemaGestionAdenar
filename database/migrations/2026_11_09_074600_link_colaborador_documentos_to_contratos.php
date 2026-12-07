<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('colaborador_documentos', function (Blueprint $table) {
            $table->foreignId('contrato_id')
                ->nullable()
                ->after('colaborador_id')
                ->constrained('colaborador_contratos')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('colaborador_documentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contrato_id');
        });
    }
};
