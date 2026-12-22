<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $itemIds = DB::table('vehiculo_inspecciones_5s')
            ->select('modulacion_item_id')
            ->groupBy('modulacion_item_id')
            ->orderBy('modulacion_item_id')
            ->pluck('modulacion_item_id');

        foreach ($itemIds as $itemId) {
            DB::transaction(function () use ($itemId): void {
                $item = DB::table('modulacion_items as items')
                    ->join('modulaciones', 'modulaciones.id', '=', 'items.modulacion_id')
                    ->where('items.id', $itemId)
                    ->first([
                        'items.colaborador_id as colaborador_original_id',
                        'items.created_at as item_created_at',
                        'modulaciones.created_at as modulacion_created_at',
                    ]);

                $inspecciones = DB::table('vehiculo_inspecciones_5s')
                    ->where('modulacion_item_id', $itemId)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();

                if ($inspecciones->isEmpty()) {
                    return;
                }

                $colaboradorOriginalId = $inspecciones->first()->colaborador_id
                    ?? $item?->colaborador_original_id;

                $inspeccionPrincipal = $inspecciones->first(
                    fn (object $inspeccion): bool => $colaboradorOriginalId !== null
                        && (int) $inspeccion->colaborador_id === (int) $colaboradorOriginalId
                ) ?? $inspecciones->first();
                $inspeccionOriginal = $colaboradorOriginalId !== null
                    ? $inspecciones->first(
                        fn (object $inspeccion): bool => (int) $inspeccion->colaborador_id === (int) $colaboradorOriginalId
                    )
                    : null;

                $fechaAsignacionOriginal = $item?->item_created_at
                    ?? $item?->modulacion_created_at
                    ?? $inspeccionPrincipal->created_at
                    ?? now()->toDateTimeString();

                $asignacionOriginalId = $colaboradorOriginalId !== null
                    ? $this->crearAsignacion(
                        (int) $inspeccionPrincipal->id,
                        (int) $colaboradorOriginalId,
                        'original',
                        $fechaAsignacionOriginal,
                        null
                    )
                    : null;

                $evaluacionesPorColaborador = [];
                if ($asignacionOriginalId !== null) {
                    $evaluacionesPorColaborador[(int) $colaboradorOriginalId] = $this->crearEvaluacion(
                        $asignacionOriginalId,
                        (int) $inspeccionPrincipal->id,
                        $inspeccionOriginal !== null ? (int) $inspeccionOriginal->id : null
                    );
                }

                $asignacionEfectivaId = $asignacionOriginalId;
                $evaluacionEfectivaId = $asignacionOriginalId !== null
                    ? $evaluacionesPorColaborador[(int) $colaboradorOriginalId]
                    : null;

                foreach ($inspecciones as $inspeccion) {
                    $colaboradorId = $inspeccion->colaborador_id !== null
                        ? (int) $inspeccion->colaborador_id
                        : ($colaboradorOriginalId !== null ? (int) $colaboradorOriginalId : null);

                    if ($colaboradorId === null) {
                        continue;
                    }

                    if (! isset($evaluacionesPorColaborador[$colaboradorId])) {
                        $fechaRescate = $inspeccion->created_at ?? now()->toDateTimeString();
                        $asignacionId = $this->crearAsignacion(
                            (int) $inspeccionPrincipal->id,
                            $colaboradorId,
                            'rescate',
                            $fechaRescate,
                            $inspeccion->usuario_flota_id
                        );
                        $evaluacionId = $this->crearEvaluacion(
                            $asignacionId,
                            (int) $inspeccionPrincipal->id,
                            (int) $inspeccion->id
                        );
                        $evaluacionesPorColaborador[$colaboradorId] = $evaluacionId;

                        if ($asignacionEfectivaId !== null && $evaluacionEfectivaId !== null) {
                            DB::table('vehiculo_inspeccion_5s_asignaciones')
                                ->where('id', $asignacionEfectivaId)
                                ->update([
                                    'reemplazado_en' => $fechaRescate,
                                    'updated_at' => now(),
                                ]);
                        }

                        $asignacionEfectivaId = $asignacionId;
                        $evaluacionEfectivaId = $evaluacionId;
                    }

                    $evaluacionId = $evaluacionesPorColaborador[$colaboradorId];
                    $this->moverDatosEvaluacion((int) $inspeccion->id, (int) $inspeccionPrincipal->id, $evaluacionId);

                    if ((int) $inspeccion->id !== (int) $inspeccionPrincipal->id) {
                        $this->conservarTripulantes((int) $inspeccion->id, (int) $inspeccionPrincipal->id);
                    }
                }

                if ($colaboradorOriginalId !== null) {
                    DB::table('vehiculo_inspecciones_5s')
                        ->where('id', $inspeccionPrincipal->id)
                        ->update([
                            'colaborador_id' => (int) $colaboradorOriginalId,
                            'firma_conductor' => null,
                            'firmado_conductor_at' => null,
                            'firma_flota' => null,
                            'firmado_flota_at' => null,
                            'usuario_flota_id' => null,
                            'estado' => 'borrador',
                            'updated_at' => now(),
                        ]);
                }

                $idsDuplicados = $inspecciones
                    ->reject(fn (object $inspeccion): bool => (int) $inspeccion->id === (int) $inspeccionPrincipal->id)
                    ->pluck('id')
                    ->all();

                if ($idsDuplicados !== []) {
                    DB::table('vehiculo_inspecciones_5s')
                        ->whereIn('id', $idsDuplicados)
                        ->delete();
                }
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException(
            'This data migration consolidates inspections and preserves individual evidence; rollback would lose that history.'
        );
    }

    private function crearAsignacion(
        int $inspeccionId,
        int $colaboradorId,
        string $tipo,
        string $asignadoEn,
        ?int $asignadoPor
    ): int {
        $existingId = DB::table('vehiculo_inspeccion_5s_asignaciones')
            ->where('inspeccion_id', $inspeccionId)
            ->where('colaborador_id', $colaboradorId)
            ->where('tipo', $tipo)
            ->where('asignado_en', $asignadoEn)
            ->value('id');
        if ($existingId !== null) {
            return (int) $existingId;
        }

        return (int) DB::table('vehiculo_inspeccion_5s_asignaciones')->insertGetId([
            'inspeccion_id' => $inspeccionId,
            'colaborador_id' => $colaboradorId,
            'tipo' => $tipo,
            'asignado_en' => $asignadoEn,
            'asignado_por' => $asignadoPor,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function crearEvaluacion(int $asignacionId, int $inspeccionPrincipalId, ?int $inspeccionFuenteId): int
    {
        $existingId = DB::table('vehiculo_inspeccion_5s_evaluaciones')
            ->where('asignacion_id', $asignacionId)
            ->value('id');
        if ($existingId !== null) {
            return (int) $existingId;
        }

        $respuestas = $inspeccionFuenteId === null
            ? collect()
            : DB::table('vehiculo_inspeccion_5s_respuestas')
                ->where('inspeccion_id', $inspeccionFuenteId)
                ->get(['resultado']);
        $evidencias = $inspeccionFuenteId === null
            ? collect()
            : DB::table('vehiculo_inspeccion_5s_evidencias')
                ->where('inspeccion_id', $inspeccionFuenteId)
                ->get(['created_at']);
        $evidenciaMasReciente = $evidencias->max('created_at');
        $puntaje = $respuestas->where('resultado', true)->count();

        $inspeccion = $inspeccionFuenteId === null
            ? null
            : DB::table('vehiculo_inspecciones_5s')
                ->where('id', $inspeccionFuenteId)
                ->first([
                'observaciones_generales',
                'firma_conductor',
                'firmado_conductor_at',
                'firma_flota',
                'firmado_flota_at',
                'usuario_flota_id',
                'kilometraje_actual',
            ]);

        return (int) DB::table('vehiculo_inspeccion_5s_evaluaciones')->insertGetId([
            'asignacion_id' => $asignacionId,
            'estado' => $evidencias->isNotEmpty() ? 'realizada' : 'pendiente',
            'puntaje' => $respuestas->isNotEmpty() ? $puntaje : null,
            'porcentaje' => $respuestas->isNotEmpty() ? round(($puntaje / 11) * 100, 2) : null,
            'fecha_realizacion' => $evidenciaMasReciente,
            'observaciones' => $inspeccion?->observaciones_generales,
            'firma_conductor' => $inspeccion?->firma_conductor,
            'firmado_conductor_at' => $inspeccion?->firmado_conductor_at,
            'firma_flota' => $inspeccion?->firma_flota,
            'firmado_flota_at' => $inspeccion?->firmado_flota_at,
            'usuario_flota_id' => $inspeccion?->usuario_flota_id,
            'kilometraje_actual' => $inspeccion?->kilometraje_actual,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function moverDatosEvaluacion(int $inspeccionFuenteId, int $inspeccionPrincipalId, int $evaluacionId): void
    {
        DB::table('vehiculo_inspeccion_5s_respuestas')
            ->where('inspeccion_id', $inspeccionFuenteId)
            ->whereNull('evaluacion_id')
            ->update([
                'inspeccion_id' => $inspeccionPrincipalId,
                'evaluacion_id' => $evaluacionId,
            ]);

        DB::table('vehiculo_inspeccion_5s_evidencias')
            ->where('inspeccion_id', $inspeccionFuenteId)
            ->whereNull('evaluacion_id')
            ->update([
                'inspeccion_id' => $inspeccionPrincipalId,
                'evaluacion_id' => $evaluacionId,
            ]);
    }

    private function conservarTripulantes(int $inspeccionFuenteId, int $inspeccionPrincipalId): void
    {
        $tripulantes = DB::table('vehiculo_inspeccion_5s_tripulantes')
            ->where('inspeccion_id', $inspeccionFuenteId)
            ->get(['colaborador_id', 'created_at', 'updated_at']);

        foreach ($tripulantes as $tripulante) {
            DB::table('vehiculo_inspeccion_5s_tripulantes')->insertOrIgnore([
                'inspeccion_id' => $inspeccionPrincipalId,
                'colaborador_id' => $tripulante->colaborador_id,
                'created_at' => $tripulante->created_at,
                'updated_at' => $tripulante->updated_at,
            ]);
        }
    }
};
