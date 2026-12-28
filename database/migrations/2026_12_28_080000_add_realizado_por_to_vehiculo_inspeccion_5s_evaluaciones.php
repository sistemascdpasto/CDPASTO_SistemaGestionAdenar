<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vehiculo_inspeccion_5s_evaluaciones', 'realizado_por_colaborador_id')) {
            Schema::table('vehiculo_inspeccion_5s_evaluaciones', function (Blueprint $table): void {
                $table->foreignId('realizado_por_colaborador_id')
                    ->nullable()
                    ->after('asignacion_id')
                    ->constrained('colaboradores')
                    ->nullOnDelete();
            });
        }

        DB::table('vehiculo_inspeccion_5s_evaluaciones as evaluaciones')
            ->join('vehiculo_inspeccion_5s_asignaciones as asignaciones', 'asignaciones.id', '=', 'evaluaciones.asignacion_id')
            ->where('evaluaciones.estado', 'realizada')
            ->whereNull('evaluaciones.realizado_por_colaborador_id')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('vehiculo_inspeccion_5s_evidencias as evidencias')
                    ->whereColumn('evidencias.evaluacion_id', 'evaluaciones.id');
            })
            ->select([
                'evaluaciones.id',
                'asignaciones.colaborador_id',
            ])
            ->orderBy('evaluaciones.id')
            ->get()
            ->each(function (object $evaluacion): void {
                DB::table('vehiculo_inspeccion_5s_evaluaciones')
                    ->where('id', $evaluacion->id)
                    ->update(['realizado_por_colaborador_id' => $evaluacion->colaborador_id]);
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('vehiculo_inspeccion_5s_evaluaciones', 'realizado_por_colaborador_id')) {
            Schema::table('vehiculo_inspeccion_5s_evaluaciones', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('realizado_por_colaborador_id');
            });
        }
    }
};
