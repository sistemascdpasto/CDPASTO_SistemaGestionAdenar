<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalidas = DB::table('contrato_prorrogas as prorroga')
            ->leftJoin('colaborador_contratos as contrato', 'contrato.id', '=', 'prorroga.contrato_id')
            ->whereNull('prorroga.contrato_id')
            ->orWhereNull('contrato.id')
            ->orWhereColumn('contrato.colaborador_id', '<>', 'prorroga.colaborador_id')
            ->select([
                'prorroga.id',
                'prorroga.colaborador_id',
                'prorroga.contrato_id',
                'prorroga.tipo',
                'prorroga.fecha_anterior',
                'prorroga.fecha_nueva',
            ])
            ->orderBy('prorroga.id')
            ->get();

        if ($invalidas->isNotEmpty()) {
            $detalle = $invalidas->map(function (object $registro): string {
                $contratos = DB::table('colaborador_contratos')
                    ->where('colaborador_id', $registro->colaborador_id)
                    ->orderBy('id')
                    ->get(['id', 'fecha_inicio', 'fecha_fin'])
                    ->map(fn (object $contrato): string => sprintf(
                        '#%d(%s..%s)',
                        $contrato->id,
                        $contrato->fecha_inicio ?? 'sin inicio',
                        $contrato->fecha_fin ?? 'indefinido',
                    ))
                    ->implode(', ');

                return sprintf(
                    'prórroga #%d, colaborador #%d, contrato_id=%s, tipo=%s, fechas=%s→%s, contratos del colaborador=[%s]',
                    $registro->id,
                    $registro->colaborador_id,
                    $registro->contrato_id ?? 'NULL',
                    $registro->tipo,
                    $registro->fecha_anterior ?? 'NULL',
                    $registro->fecha_nueva ?? 'NULL',
                    $contratos ?: 'ninguno',
                );
            })->implode(PHP_EOL);

            throw new RuntimeException(
                "No se puede hacer obligatorio contrato_id: resuelva estos registros y vuelva a ejecutar la migración:"
                .PHP_EOL.$detalle,
            );
        }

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
