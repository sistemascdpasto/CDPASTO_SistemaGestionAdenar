<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CRITERIO_A_PREGUNTAS = [
        'seiri' => ['s1_c1', 's1_c2'],
        'seiton' => ['s2_c1', 's2_c2'],
        'seiso' => ['s3_c1', 's3_c2', 's3_c3'],
        'seiketsu' => ['s4_c1', 's4_c2'],
        'shitsuke' => ['s5_c1', 's5_c2'],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('vehiculo_inspeccion_5s_criterios')
                ->whereIn('criterio', array_keys(self::CRITERIO_A_PREGUNTAS))
                ->orderBy('id')
                ->chunkById(200, function ($criteriosAntiguos): void {
                    foreach ($criteriosAntiguos as $criterioAntiguo) {
                        foreach (self::CRITERIO_A_PREGUNTAS[$criterioAntiguo->criterio] as $criterioNuevo) {
                            DB::table('vehiculo_inspeccion_5s_criterios')->insertOrIgnore([
                                'vehiculo_inspeccion_5s_id' => $criterioAntiguo->vehiculo_inspeccion_5s_id,
                                'criterio' => $criterioNuevo,
                                'resultado' => $criterioAntiguo->resultado,
                                'accion_correctiva' => $criterioAntiguo->accion_correctiva,
                                'responsable_id' => $criterioAntiguo->responsable_id,
                                'created_at' => $criterioAntiguo->created_at,
                                'updated_at' => $criterioAntiguo->updated_at,
                            ]);
                        }

                        DB::table('vehiculo_inspeccion_5s_criterios')
                            ->where('id', $criterioAntiguo->id)
                            ->delete();
                    }
                });
        });
    }

    public function down(): void
    {
        foreach (self::CRITERIO_A_PREGUNTAS as $criterioAntiguo => $criteriosNuevos) {
            DB::table('vehiculo_inspeccion_5s_criterios')
                ->whereIn('criterio', $criteriosNuevos)
                ->select('vehiculo_inspeccion_5s_id')
                ->distinct()
                ->orderBy('vehiculo_inspeccion_5s_id')
                ->chunkById(200, function ($inspecciones) use ($criterioAntiguo, $criteriosNuevos): void {
                    $inspeccionIds = $inspecciones->pluck('vehiculo_inspeccion_5s_id');
                    $criteriosPorInspeccion = DB::table('vehiculo_inspeccion_5s_criterios')
                        ->whereIn('vehiculo_inspeccion_5s_id', $inspeccionIds)
                        ->whereIn('criterio', $criteriosNuevos)
                        ->get()
                        ->groupBy('vehiculo_inspeccion_5s_id');

                    foreach ($criteriosPorInspeccion as $inspeccionId => $criterios) {
                        $acciones = $criterios->pluck('accion_correctiva')
                            ->filter(fn ($accion) => is_string($accion) && trim($accion) !== '')
                            ->unique()
                            ->implode("\n");

                        DB::table('vehiculo_inspeccion_5s_criterios')->updateOrInsert(
                            [
                                'vehiculo_inspeccion_5s_id' => $inspeccionId,
                                'criterio' => $criterioAntiguo,
                            ],
                            [
                                'resultado' => $criterios->every(fn ($criterio) => (bool) $criterio->resultado),
                                'accion_correctiva' => $acciones !== '' ? mb_substr($acciones, 0, 500) : null,
                                'responsable_id' => $criterios->first(fn ($criterio) => $criterio->responsable_id !== null)
                                    ?->responsable_id,
                                'created_at' => $criterios->min('created_at'),
                                'updated_at' => $criterios->max('updated_at'),
                            ]
                        );

                        DB::table('vehiculo_inspeccion_5s_criterios')
                            ->where('vehiculo_inspeccion_5s_id', $inspeccionId)
                            ->whereIn('criterio', $criteriosNuevos)
                            ->delete();
                    }
                }, 'vehiculo_inspeccion_5s_id');
        }
    }
};
