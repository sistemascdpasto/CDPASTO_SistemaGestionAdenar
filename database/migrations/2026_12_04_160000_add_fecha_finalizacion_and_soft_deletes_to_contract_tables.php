<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tablas = [
        'colaborador_contratos',
        'contrato_prorrogas',
        'preavisos',
        'colaborador_documentos',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('colaborador_contratos', 'fecha_finalizacion')) {
            Schema::table('colaborador_contratos', function (Blueprint $table): void {
                $table->date('fecha_finalizacion')->nullable();
            });
        }

        foreach ($this->tablas as $tabla) {
            if (! Schema::hasColumn($tabla, 'deleted_at')) {
                Schema::table($tabla, function (Blueprint $table): void {
                    $table->softDeletes();
                });
            }
        }

        $finalizaciones = DB::table('contrato_prorrogas as prorroga')
            ->join('colaborador_contratos as contrato', function ($join): void {
                $join->on('contrato.id', '=', 'prorroga.contrato_id')
                    ->on('contrato.colaborador_id', '=', 'prorroga.colaborador_id');
            })
            ->where('prorroga.tipo', 'finalizacion')
            ->whereNotNull('prorroga.fecha_nueva')
            ->groupBy('prorroga.contrato_id')
            ->havingRaw('COUNT(*) = 1')
            ->selectRaw('prorroga.contrato_id, MIN(prorroga.fecha_nueva) as fecha_finalizacion')
            ->get();

        foreach ($finalizaciones as $finalizacion) {
            DB::table('colaborador_contratos')
                ->where('id', $finalizacion->contrato_id)
                ->whereNull('fecha_finalizacion')
                ->update(['fecha_finalizacion' => $finalizacion->fecha_finalizacion]);
        }
    }

    public function down(): void
    {
        foreach ($this->tablas as $tabla) {
            if (Schema::hasColumn($tabla, 'deleted_at')
                && DB::table($tabla)->whereNotNull('deleted_at')->exists()) {
                throw new RuntimeException("No se puede revertir: {$tabla} ya contiene registros eliminados lógicamente.");
            }
        }

        if (Schema::hasColumn('colaborador_contratos', 'fecha_finalizacion')
            && DB::table('colaborador_contratos')->whereNotNull('fecha_finalizacion')->exists()) {
            throw new RuntimeException('No se puede revertir: hay fechas de finalización registradas.');
        }

        foreach ($this->tablas as $tabla) {
            if (Schema::hasColumn($tabla, 'deleted_at')) {
                Schema::table($tabla, function (Blueprint $table): void {
                    $table->dropSoftDeletes();
                });
            }
        }

        if (Schema::hasColumn('colaborador_contratos', 'fecha_finalizacion')) {
            Schema::table('colaborador_contratos', function (Blueprint $table): void {
                $table->dropColumn('fecha_finalizacion');
            });
        }
    }
};
