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
        $tabla = 'colaborador_contrato_auditorias';

        if (! Schema::hasTable($tabla)) {
            Schema::create($tabla, function (Blueprint $table): void {
                $table->id();
                $table->foreignId('colaborador_id')->nullable()->constrained('colaboradores')->nullOnDelete();
                $table->foreignId('contrato_id')->nullable()->constrained('colaborador_contratos')->nullOnDelete();
                $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('entidad', 32);
                $table->unsignedBigInteger('entidad_id');
                $table->string('accion', 16);
                $table->json('cambios')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex($tabla, ['colaborador_id', 'created_at'])) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->index(['colaborador_id', 'created_at'], 'cc_audit_colaborador_created_idx');
            });
        }

        if (! Schema::hasIndex($tabla, ['entidad', 'entidad_id', 'created_at'])) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->index(['entidad', 'entidad_id', 'created_at'], 'cc_audit_entidad_created_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('colaborador_contrato_auditorias');
    }
};
