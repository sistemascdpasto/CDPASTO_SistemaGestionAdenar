<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CRITERIOS = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'];

    public function up(): void
    {
        $criteriosTableExisted = Schema::hasTable('vehiculo_inspeccion_5s_criterios');
        $legacyColumns = collect(self::CRITERIOS)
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
                $table->unsignedBigInteger('vehiculo_inspeccion_5s_id');
                $table->foreign('vehiculo_inspeccion_5s_id', 'insp5s_criterios_insp_fk')
                    ->references('id')
                    ->on('vehiculo_inspecciones_5s')
                    ->cascadeOnDelete();
                $table->string('criterio', 20);
                $table->boolean('resultado')->default(true);
                $table->text('accion_correctiva')->nullable();
                $table->unsignedBigInteger('responsable_id')->nullable();
                $table->foreign('responsable_id', 'insp5s_criterios_resp_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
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
                    ...collect(self::CRITERIOS)->flatMap(fn (string $criterio) => [
                        "inspecciones.{$criterio}_ok",
                        "inspecciones.{$criterio}_observacion",
                    ])->all(),
                ])
                ->orderBy('inspecciones.id')
                ->chunk(200, function ($inspecciones): void {
                    $registros = [];

                    foreach ($inspecciones as $inspeccion) {
                        foreach (self::CRITERIOS as $criterio) {
                            $registros[] = [
                                'vehiculo_inspeccion_5s_id' => $inspeccion->inspeccion_id,
                                'criterio' => $criterio,
                                'resultado' => (bool) $inspeccion->{"{$criterio}_ok"},
                                'accion_correctiva' => $inspeccion->{"{$criterio}_observacion"},
                                'responsable_id' => $inspeccion->responsable_id,
                                'created_at' => $inspeccion->created_at,
                                'updated_at' => $inspeccion->updated_at,
                            ];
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
            foreach (self::CRITERIOS as $criterio) {
                $table->boolean("{$criterio}_ok")->default(true);
                $table->string("{$criterio}_observacion", 500)->nullable();
            }
        });

        $valoresPorInspeccion = [];

        DB::table('vehiculo_inspeccion_5s_criterios')
            ->orderBy('id')
            ->chunk(500, function ($criterios) use (&$valoresPorInspeccion): void {
                foreach ($criterios as $criterio) {
                    $id = $criterio->vehiculo_inspeccion_5s_id;
                    $valoresPorInspeccion[$id]["{$criterio->criterio}_ok"] = (bool) $criterio->resultado;
                    $valoresPorInspeccion[$id]["{$criterio->criterio}_observacion"] =
                        $criterio->accion_correctiva !== null
                            ? mb_substr($criterio->accion_correctiva, 0, 500)
                            : null;
                }
            });

        foreach ($valoresPorInspeccion as $id => $valores) {
            DB::table('vehiculo_inspecciones_5s')->where('id', $id)->update($valores);
        }

        Schema::dropIfExists('vehiculo_inspeccion_5s_criterios');
    }
};
