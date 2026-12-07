<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preavisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('colaborador_id')->constrained('colaboradores')->cascadeOnDelete();
            $table->foreignId('contrato_id')->constrained('colaborador_contratos')->cascadeOnDelete();
            $table->foreignId('prorroga_id')->nullable()->constrained('contrato_prorrogas')->cascadeOnDelete();
            $table->date('fecha');
            $table->date('fecha_desde')->nullable();
            $table->date('fecha_hasta')->nullable();
            $table->string('documento_path')->nullable();
            $table->string('documento_nombre')->nullable();
            $table->timestamps();

            $table->index(['colaborador_id', 'fecha']);
            $table->index('contrato_id');
            $table->index('prorroga_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preavisos');
    }
};
