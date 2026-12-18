<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
        // Esta migración conservada solo como compatibilidad histórica.
        // La tabla final de respuestas y el catálogo son creados por
        // 2026_12_18_120000_reestructurar_inspecciones_5s_tables.php.
        return;

        $criteriosTableExisted = Schema::hasTable('vehiculo_inspeccion_5s_criterios');
        $criteriosLegacy = array_keys(self::CRITERIO_A_PREGUNTAS);
        $legacyColumns = collect($criteriosLegacy)
            ->flatMap(fn (string $criterio) => [
                "{$criterio}_ok",
                "{$criterio}_observacion",
            ])
            ->all();
        $presentLegacyColumns = array_filter(
            $legacyColumns,
            fn (string $column) => Schema::hasColumn('vehiculo_inspecciones_5s', $column)
        );

        if ($presentLegacyColumns !== [] && count($presentLegacyColumns) !== count($legacyColumns)) {
            throw new RuntimeException(
                'The legacy 5S columns are only partially present; refusing to continue the migration.'
            );
        }

        if ($presentLegacyColumns === [] && ! $criteriosTableExisted) {
            throw new RuntimeException(
                'The legacy 5S columns are missing and the criteria table did not previously exist.'
            );
        }

        if (! $criteriosTableExisted) {
            Schema::create('vehiculo_inspeccion_5s_criterios', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vehiculo_inspeccion_5s_id')
                    ->constrained('vehiculo_inspecciones_5s')
                    ->cascadeOnDelete();
                $table->string('criterio', 20);
                $table->boolean('resultado')->default(true);
                $table->text('accion_correctiva')->nullable();
                $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(
                    ['vehiculo_inspeccion_5s_id', 'criterio'],
                    'inspeccion_5s_criterio_unique'
                );
            });
        }

        if ($presentLegacyColumns !== []) {
            DB::table('vehiculo_inspecciones_5s as inspecciones')
                ->leftJoin('colaboradores as colaboradores', 'colaboradores.id', '=', 'inspecciones.colaborador_id')
                ->select([
                    'inspecciones.id as inspeccion_id',
                    'inspecciones.created_at',
                    'inspecciones.updated_at',
                    'colaboradores.user_id as responsable_id',
                    ...collect($criteriosLegacy)->flatMap(fn (string $criterio) => [
                        "inspecciones.{$criterio}_ok",
                        "inspecciones.{$criterio}_observacion",
                    ])->all(),
                ])
                ->orderBy('inspecciones.id')
                ->chunk(200, function ($inspecciones): void {
                    $registros = [];

                    foreach ($inspecciones as $inspeccion) {
                        foreach (self::CRITERIO_A_PREGUNTAS as $criterio => $preguntas) {
                            foreach ($preguntas as $pregunta) {
                                $registros[] = [
                                    'vehiculo_inspeccion_5s_id' => $inspeccion->inspeccion_id,
                                    'criterio' => $pregunta,
                                    'resultado' => (bool) $inspeccion->{"{$criterio}_ok"},
                                    'accion_correctiva' => $inspeccion->{"{$criterio}_observacion"},
                                    'responsable_id' => $inspeccion->responsable_id,
                                    'created_at' => $inspeccion->created_at,
                                    'updated_at' => $inspeccion->updated_at,
                                ];
                            }
                        }
                    }

                    DB::table('vehiculo_inspeccion_5s_criterios')->insertOrIgnore($registros);
                });

            Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table) use ($legacyColumns): void {
                $table->dropColumn($legacyColumns);
            });
        }
    }

    public function down(): void
    {
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            foreach (array_keys(self::CRITERIO_A_PREGUNTAS) as $criterio) {
                $table->boolean("{$criterio}_ok")->default(true);
                $table->string("{$criterio}_observacion", 500)->nullable();
            }
        });

        $valoresPorInspeccion = [];
        $accionesPorInspeccion = [];

        DB::table('vehiculo_inspeccion_5s_criterios')
            ->orderBy('id')
            ->chunk(500, function ($criterios) use (&$valoresPorInspeccion, &$accionesPorInspeccion): void {
                foreach ($criterios as $criterio) {
                    $id = $criterio->vehiculo_inspeccion_5s_id;

                    foreach (self::CRITERIO_A_PREGUNTAS as $criterioAntiguo => $preguntas) {
                        if ($criterio->criterio === $criterioAntiguo) {
                            $valoresPorInspeccion[$id]["{$criterioAntiguo}_ok"] = (bool) $criterio->resultado;
                            if (is_string($criterio->accion_correctiva) && trim($criterio->accion_correctiva) !== '') {
                                $accionesPorInspeccion[$id][$criterioAntiguo][] = trim($criterio->accion_correctiva);
                            }
                            break;
                        }

                        if (in_array($criterio->criterio, $preguntas, true)) {
                            $campoResultado = "{$criterioAntiguo}_ok";
                            $valoresPorInspeccion[$id][$campoResultado] =
                                ($valoresPorInspeccion[$id][$campoResultado] ?? true)
                                && (bool) $criterio->resultado;

                            if (is_string($criterio->accion_correctiva) && trim($criterio->accion_correctiva) !== '') {
                                $accionesPorInspeccion[$id][$criterioAntiguo][] = trim($criterio->accion_correctiva);
                            }
                            break;
                        }
                    }
                }
            });

        foreach ($valoresPorInspeccion as $id => $valores) {
            foreach (array_keys(self::CRITERIO_A_PREGUNTAS) as $criterio) {
                $acciones = collect($accionesPorInspeccion[$id][$criterio] ?? [])
                    ->unique()
                    ->implode("\n");

                $valores["{$criterio}_observacion"] = $acciones !== ''
                    ? mb_substr($acciones, 0, 500)
                    : null;
            }

            DB::table('vehiculo_inspecciones_5s')->where('id', $id)->update($valores);
        }

        Schema::dropIfExists('vehiculo_inspeccion_5s_criterios');
    }
};
