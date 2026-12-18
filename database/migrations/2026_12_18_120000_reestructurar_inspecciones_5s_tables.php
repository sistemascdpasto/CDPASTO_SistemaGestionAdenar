<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const MAIN = 'vehiculo_inspecciones_5s';
    private const LEGACY_RESPUESTAS = 'vehiculo_inspeccion_5s_respuestas_legacy';
    private const CRITERIOS = 'vehiculo_inspeccion_5s_criterios';
    private const RESPUESTAS = 'vehiculo_inspeccion_5s_respuestas';
    private const EVIDENCIAS = 'vehiculo_inspeccion_5s_evidencias';
    private const TRIPULANTES = 'vehiculo_inspeccion_5s_tripulantes';
    private const KILOMETRAJES = 'vehiculo_kilometros_diarios';

    public function up(): void
    {
        if (! Schema::hasTable(self::MAIN)) {
            return;
        }

        if (Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones_conductores')) {
            Schema::drop('vehiculo_inspeccion_5s_evaluaciones_conductores');
        }

        if (Schema::hasTable(self::CRITERIOS)
            && ! Schema::hasColumn(self::CRITERIOS, 'etapa')
            && ! Schema::hasTable(self::LEGACY_RESPUESTAS)) {
            Schema::rename(self::CRITERIOS, self::LEGACY_RESPUESTAS);
        }

        $this->crearCatalogo();
        $this->crearRespuestas();
        $this->crearEvidencias();
        $this->crearTripulantes();
        $this->ampliarInspeccionPrincipal();
        $this->migrarDatosExistentes();

    }

    public function down(): void
    {
        if (Schema::hasTable(self::TRIPULANTES)) {
            Schema::drop(self::TRIPULANTES);
        }
        if (Schema::hasTable(self::EVIDENCIAS)) {
            Schema::drop(self::EVIDENCIAS);
        }
        if (Schema::hasTable(self::RESPUESTAS)) {
            Schema::drop(self::RESPUESTAS);
        }
        if (Schema::hasTable(self::CRITERIOS)) {
            Schema::drop(self::CRITERIOS);
        }
        if (Schema::hasTable(self::LEGACY_RESPUESTAS)) {
            Schema::rename(self::LEGACY_RESPUESTAS, self::CRITERIOS);
        }
    }

    private function crearCatalogo(): void
    {
        if (Schema::hasTable(self::CRITERIOS)) {
            return;
        }

        Schema::create(self::CRITERIOS, function (Blueprint $table): void {
            $table->id();
            $table->string('etapa', 100);
            $table->string('nombre', 255);
            $table->text('descripcion');
            $table->unsignedInteger('orden');
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['etapa', 'orden'], '5s_criterio_etapa_orden_unique');
        });

        $criterios = [
            ['S1 - CLASIFICAR', 'Clasificar 1', 'La cabina está libre de objetos innecesarios o ajenos a la operación.', 1],
            ['S1 - CLASIFICAR', 'Clasificar 2', 'Se retiraron residuos, elementos dañados o materiales que no se utilizan.', 2],
            ['S2 - ORDENAR', 'Ordenar 1', 'Herramientas, equipos y accesorios están organizados y asegurados.', 3],
            ['S2 - ORDENAR', 'Ordenar 2', 'Documentos y elementos de uso frecuente están ubicados en un lugar definido.', 4],
            ['S3 - LIMPIAR', 'Limpiar 1', 'La cabina, tablero, asientos y superficies interiores están limpios.', 5],
            ['S3 - LIMPIAR', 'Limpiar 2', 'El exterior del vehículo y los espejos se encuentran limpios.', 6],
            ['S3 - LIMPIAR', 'Limpiar 3', 'La zona de carga está limpia y libre de residuos.', 7],
            ['S4 - ESTANDARIZAR', 'Estandarizar 1', 'Los elementos de seguridad y emergencia están organizados y accesibles.', 8],
            ['S4 - ESTANDARIZAR', 'Estandarizar 2', 'Se mantienen las condiciones de orden y limpieza establecidas.', 9],
            ['S5 - DISCIPLINA', 'Disciplina 1', 'El conductor realiza y mantiene hábitos de orden y limpieza diariamente.', 10],
            ['S5 - DISCIPLINA', 'Disciplina 2', 'El conductor reporta oportunamente daños, faltantes o condiciones fuera del estándar.', 11],
        ];

        $ahora = now();
        foreach ($criterios as [$etapa, $nombre, $descripcion, $orden]) {
            DB::table(self::CRITERIOS)->insert([
                'etapa' => $etapa,
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'orden' => $orden,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    private function crearRespuestas(): void
    {
        if (Schema::hasTable(self::RESPUESTAS)) {
            return;
        }

        Schema::create(self::RESPUESTAS, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspeccion_id')
                ->constrained(self::MAIN)
                ->cascadeOnDelete();
            $table->foreignId('criterio_id')
                ->constrained(self::CRITERIOS)
                ->restrictOnDelete();
            $table->boolean('resultado');
            $table->text('hallazgo')->nullable();
            $table->text('accion_correctiva')->nullable();
            $table->timestamps();
            $table->unique(['inspeccion_id', 'criterio_id'], '5s_respuesta_inspec_criterio_unique');
        });
    }

    private function crearEvidencias(): void
    {
        if (Schema::hasTable(self::EVIDENCIAS)) {
            return;
        }

        Schema::create(self::EVIDENCIAS, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspeccion_id')
                ->constrained(self::MAIN)
                ->cascadeOnDelete();
            $table->string('archivo_path');
            $table->string('nombre_original')->nullable();
            $table->timestamps();
        });
    }

    private function crearTripulantes(): void
    {
        if (Schema::hasTable(self::TRIPULANTES)) {
            return;
        }

        Schema::create(self::TRIPULANTES, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inspeccion_id')
                ->constrained(self::MAIN)
                ->cascadeOnDelete();
            $table->foreignId('colaborador_id')
                ->constrained('colaboradores')
                ->restrictOnDelete();
            $table->timestamps();
            $table->unique(['inspeccion_id', 'colaborador_id'], '5s_tripulante_inspec_colab_unique');
        });
    }

    private function ampliarInspeccionPrincipal(): void
    {
        Schema::table(self::MAIN, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::MAIN, 'vehiculo_id')) {
                $table->foreignId('vehiculo_id')->nullable()->after('modulacion_item_id')->constrained('vehiculos')->restrictOnDelete();
            }
            if (! Schema::hasColumn(self::MAIN, 'kilometraje_actual')) {
                $table->decimal('kilometraje_actual', 12, 2)->nullable();
            }
            if (! Schema::hasColumn(self::MAIN, 'kilometraje_diario_id')) {
                $table->foreignId('kilometraje_diario_id')->nullable()->after('kilometraje_actual')->constrained(self::KILOMETRAJES)->nullOnDelete();
            }
            if (! Schema::hasColumn(self::MAIN, 'fecha_hora')) {
                $table->dateTime('fecha_hora')->nullable()->after('fecha');
            }
            if (! Schema::hasColumn(self::MAIN, 'firma_conductor')) {
                $table->string('firma_conductor')->nullable()->after('kilometraje_actual');
            }
            if (! Schema::hasColumn(self::MAIN, 'firmado_conductor_at')) {
                $table->dateTime('firmado_conductor_at')->nullable();
            }
            if (! Schema::hasColumn(self::MAIN, 'usuario_flota_id')) {
                $table->foreignId('usuario_flota_id')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn(self::MAIN, 'firma_flota')) {
                $table->string('firma_flota')->nullable();
            }
            if (! Schema::hasColumn(self::MAIN, 'firmado_flota_at')) {
                $table->dateTime('firmado_flota_at')->nullable();
            }
            if (! Schema::hasColumn(self::MAIN, 'estado')) {
                $table->string('estado', 30)->default('pendiente_firma_flota');
            }
        });
    }

    private function migrarDatosExistentes(): void
    {
        DB::table(self::MAIN)->orderBy('id')->chunkById(200, function ($inspecciones): void {
            foreach ($inspecciones as $inspeccion) {
                $vehiculoId = DB::table('vehiculos')
                    ->whereRaw('UPPER(TRIM(placa)) = ?', [Str::upper(trim((string) ($inspeccion->placa ?? '')))])
                    ->value('id');

                $firmaConductor = $inspeccion->firma_conductor_path ?? null;
                $firmaFlota = $inspeccion->firma_flota_path ?? null;

                $kilometrajeDiarioId = null;
                if (Schema::hasTable(self::KILOMETRAJES) && isset($inspeccion->placa, $inspeccion->fecha)) {
                    $placa = Str::upper(trim((string) $inspeccion->placa));
                    $placaSinPrefijo = Str::startsWith($placa, 'CO') && strlen($placa) === 8
                        ? substr($placa, 2)
                        : $placa;

                    $kilometrajeDiarioId = DB::table(self::KILOMETRAJES)
                        ->whereDate('fecha', $inspeccion->fecha)
                        ->get(['id', 'placa'])
                        ->first(function ($registro) use ($placa, $placaSinPrefijo): bool {
                            $registroPlaca = Str::upper(trim((string) $registro->placa));
                            $registroSinPrefijo = Str::startsWith($registroPlaca, 'CO') && strlen($registroPlaca) === 8
                                ? substr($registroPlaca, 2)
                                : $registroPlaca;

                            return $registroSinPrefijo === $placaSinPrefijo || $registroPlaca === $placa;
                        })?->id;
                }

                $estado = $firmaFlota
                    ? 'validada'
                    : ($firmaConductor ? 'pendiente_firma_flota' : 'borrador');

                DB::table(self::MAIN)->where('id', $inspeccion->id)->update([
                    'vehiculo_id' => $vehiculoId,
                    'kilometraje_diario_id' => $kilometrajeDiarioId,
                    'fecha_hora' => ($inspeccion->fecha_hora ?? null)
                        ?: ($inspeccion->fecha.' 12:00:00'),
                    'firma_conductor' => $firmaConductor,
                    'firmado_conductor_at' => $firmaConductor ? ($inspeccion->updated_at ?? $inspeccion->created_at ?? null) : null,
                    'usuario_flota_id' => $inspeccion->firma_flota_user_id ?? null,
                    'firma_flota' => $firmaFlota,
                    'firmado_flota_at' => $firmaFlota ? ($inspeccion->updated_at ?? $inspeccion->created_at ?? null) : null,
                    'estado' => $estado,
                ]);

                $this->migrarEvidencias($inspeccion);
                $this->migrarTripulantes($inspeccion);
            }
        });

        $this->migrarRespuestas();
        $this->eliminarCamposDuplicados();
    }

    private function migrarRespuestas(): void
    {
        if (! Schema::hasTable(self::LEGACY_RESPUESTAS)) {
            return;
        }

        $claves = [
            's1_c1' => 1, 's1_c2' => 2,
            's2_c1' => 3, 's2_c2' => 4,
            's3_c1' => 5, 's3_c2' => 6, 's3_c3' => 7,
            's4_c1' => 8, 's4_c2' => 9,
            's5_c1' => 10, 's5_c2' => 11,
        ];

        DB::table(self::LEGACY_RESPUESTAS)
            ->orderBy('id')
            ->chunk(500, function ($filas) use ($claves): void {
                foreach ($filas as $fila) {
                    $orden = $claves[$fila->criterio] ?? null;
                    if ($orden === null) {
                        continue;
                    }

                    $criterioId = DB::table(self::CRITERIOS)->where('orden', $orden)->value('id');
                    if (! $criterioId) {
                        continue;
                    }

                    DB::table(self::RESPUESTAS)->insertOrIgnore([
                        'inspeccion_id' => $fila->vehiculo_inspeccion_5s_id,
                        'criterio_id' => $criterioId,
                        'resultado' => (bool) $fila->resultado,
                        'hallazgo' => null,
                        'accion_correctiva' => $fila->accion_correctiva,
                        'created_at' => $fila->created_at,
                        'updated_at' => $fila->updated_at,
                    ]);
                }
            });

        Schema::drop(self::LEGACY_RESPUESTAS);
    }

    private function migrarEvidencias(object $inspeccion): void
    {
        $rutas = json_decode((string) ($inspeccion->evidencias ?? '[]'), true);
        if (! is_array($rutas)) {
            return;
        }

        foreach (array_values(array_unique(array_filter($rutas, 'is_string'))) as $ruta) {
            DB::table(self::EVIDENCIAS)->insertOrIgnore([
                'inspeccion_id' => $inspeccion->id,
                'archivo_path' => $ruta,
                'nombre_original' => basename($ruta),
                'created_at' => $inspeccion->created_at,
                'updated_at' => $inspeccion->updated_at,
            ]);
        }
    }

    private function migrarTripulantes(object $inspeccion): void
    {
        $ids = [];
        if ($inspeccion->colaborador_id) {
            $ids[] = (int) $inspeccion->colaborador_id;
        }
        if (isset($inspeccion->colaborador_rescate_id) && $inspeccion->colaborador_rescate_id) {
            $ids[] = (int) $inspeccion->colaborador_rescate_id;
        }

        $item = DB::table('modulacion_items')->where('id', $inspeccion->modulacion_item_id)->first(['tripulacion']);
        if ($item && $item->tripulacion) {
            $tripulacion = json_decode((string) $item->tripulacion, true);
            if (is_array($tripulacion)) {
                foreach ($tripulacion as $miembro) {
                    if (! is_array($miembro)) {
                        continue;
                    }
                    $id = $miembro['colaborador_id'] ?? null;
                    if ($id) {
                        $ids[] = (int) $id;
                        continue;
                    }
                    $cedula = trim((string) ($miembro['cedula'] ?? ''));
                    if ($cedula !== '') {
                        $id = DB::table('colaboradores')->where('cedula', $cedula)->value('id');
                        if ($id) {
                            $ids[] = (int) $id;
                        }
                    }
                }
            }
        }

        foreach (array_unique($ids) as $colaboradorId) {
            if (! DB::table('colaboradores')->where('id', $colaboradorId)->exists()) {
                continue;
            }
            DB::table(self::TRIPULANTES)->insertOrIgnore([
                'inspeccion_id' => $inspeccion->id,
                'colaborador_id' => $colaboradorId,
                'created_at' => $inspeccion->created_at,
                'updated_at' => $inspeccion->updated_at,
            ]);
        }
    }

    private function eliminarCamposDuplicados(): void
    {
        if (! Schema::hasTable(self::MAIN)) {
            return;
        }

        Schema::table(self::MAIN, function (Blueprint $table): void {
            if (Schema::hasColumn(self::MAIN, 'firma_conductor_user_id')) {
                $table->dropForeign(['firma_conductor_user_id']);
            }
            if (Schema::hasColumn(self::MAIN, 'firma_flota_user_id')) {
                $table->dropForeign(['firma_flota_user_id']);
            }
            if (Schema::hasColumn(self::MAIN, 'colaborador_rescate_id')) {
                $table->dropForeign(['colaborador_rescate_id']);
            }
        });

        Schema::table(self::MAIN, function (Blueprint $table): void {
            $columnas = [
                'evidencias',
                'colaborador_rescate_id',
                'colaborador_rescate_nombres',
                'colaborador_rescate_cedula',
                'nombre_firma_conductor',
                'firma_conductor_path',
                'firma_conductor_user_id',
                'nombre_firma_flota',
                'firma_flota_path',
                'firma_flota_user_id',
            ];

            $presentes = array_values(array_filter(
                $columnas,
                fn (string $columna) => Schema::hasColumn(self::MAIN, $columna)
            ));

            if ($presentes !== []) {
                $table->dropColumn($presentes);
            }
        });

        try {
            Schema::table(self::MAIN, function (Blueprint $table): void {
                $table->dropUnique('inspeccion_5s_jornada_unique');
            });
        } catch (\Throwable) {
            // SQLite/test databases may not expose the named index.
        }
    }
};
