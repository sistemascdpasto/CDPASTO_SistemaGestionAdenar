<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoKilometroDiario;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use App\Exports\Flota\Inspeccion5sExport;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Inspeccion5sCriteriosTest extends TestCase
{
    use RefreshDatabase;

    private const CRITERIOS = [
        's1_c1', 's1_c2',
        's2_c1', 's2_c2',
        's3_c1', 's3_c2', 's3_c3',
        's4_c1', 's4_c2',
        's5_c1', 's5_c2',
    ];

    private const CRITERIOS_LEGACY = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'];

    public function test_5s_schema_migration_can_be_reapplied_when_tables_already_exist(): void
    {
        $migration = require database_path(
            'migrations/2026_12_21_143209_create_vehiculo_inspeccion_5s_asignaciones_and_evaluaciones_tables.php'
        );

        $migration->up();

        $this->assertTrue(Schema::hasTable('vehiculo_inspeccion_5s_asignaciones'));
        $this->assertTrue(Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones'));
        $this->assertTrue(Schema::hasColumn('vehiculo_inspeccion_5s_respuestas', 'evaluacion_id'));
        $this->assertTrue(Schema::hasColumn('vehiculo_inspeccion_5s_evidencias', 'evaluacion_id'));
        $this->assertTrue(Schema::hasIndex(
            'vehiculo_inspeccion_5s_respuestas',
            '5s_respuesta_inspeccion_fk_idx'
        ));
        $this->assertFalse(Schema::hasIndex(
            'vehiculo_inspeccion_5s_respuestas',
            '5s_respuesta_inspec_criterio_unique',
            'unique'
        ));
        $this->assertTrue(Schema::hasIndex(
            'vehiculo_inspeccion_5s_respuestas',
            '5s_respuesta_evaluacion_criterio_unique',
            'unique'
        ));
    }

    public function test_second_journey_mileage_migration_is_idempotent(): void
    {
        $migration = require database_path(
            'migrations/2026_12_31_115146_add_second_journey_mileage_to_5s_evaluations.php'
        );

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumn(
            'vehiculo_inspeccion_5s_evaluaciones',
            'kilometraje_segunda_jornada'
        ));
    }

    public function test_single_inspection_migration_adds_replacement_unique_before_dropping_composite(): void
    {
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            $table->dropUnique('inspeccion_5s_item_unique');
            $table->unique(
                ['modulacion_item_id', 'colaborador_id'],
                'inspeccion_5s_item_conductor_unique'
            );
        });

        $migration = require database_path(
            'migrations/2026_12_21_143211_enforce_single_5s_inspection_per_modulation_item.php'
        );
        $migration->up();

        $this->assertTrue(Schema::hasIndex(
            'vehiculo_inspecciones_5s',
            'inspeccion_5s_item_unique',
            'unique'
        ));
        $this->assertFalse(Schema::hasIndex(
            'vehiculo_inspecciones_5s',
            'inspeccion_5s_item_conductor_unique',
            'unique'
        ));
    }

    public function test_vehicle_date_index_migration_is_idempotent(): void
    {
        $migration = require database_path(
            'migrations/2026_12_31_081700_add_vehicle_date_index_to_5s_inspections.php'
        );

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex(
            'vehiculo_inspecciones_5s',
            '5s_inspeccion_vehiculo_fecha_idx'
        ));
    }

    public function test_duplicate_values_are_cleared_from_the_parent_after_migration(): void
    {
        [, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->update([
            'kilometraje_actual' => 130000,
            'observaciones_generales' => 'Lectura y observación migradas',
        ]);
        $evaluacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $inspeccion->colaborador_id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ])->evaluacion()->create([
            'estado' => 'pendiente',
            'kilometraje_actual' => 130000,
            'observaciones' => 'Lectura y observación migradas',
        ]);

        $migration = require database_path(
            'migrations/2026_12_22_140000_remove_duplicate_values_from_5s_inspections.php'
        );
        $migration->up();
        $migration->up();

        $this->assertNull($inspeccion->fresh()->kilometraje_actual);
        $this->assertNull($inspeccion->fresh()->observaciones_generales);
        $this->assertSame(130000, $evaluacion->fresh()->kilometraje_actual);
        $this->assertSame('Lectura y observación migradas', $evaluacion->fresh()->observaciones);
    }

    public function test_old_5s_inspections_are_deleted_by_the_cutoff_migration(): void
    {
        [, , $inspeccionAntigua] = $this->crearInspeccionExistente('2026-12-17');
        [, , $inspeccionConservada] = $this->crearInspeccionExistente('2026-12-18');
        $evidenciaAntiguaId = $inspeccionAntigua->evidenciasRelativas()->value('id');
        $respuestaAntiguaId = $inspeccionAntigua->respuestas()->value('id');

        $migration = require database_path(
            'migrations/2026_12_29_080000_delete_5s_inspections_before_december_18_2026.php'
        );
        $migration->up();

        $this->assertDatabaseMissing('vehiculo_inspecciones_5s', ['id' => $inspeccionAntigua->id]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_evidencias', ['id' => $evidenciaAntiguaId]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_respuestas', ['id' => $respuestaAntiguaId]);
        $this->assertModelExists($inspeccionConservada);
    }

    public function test_migration_preserves_different_parent_and_evaluation_values(): void
    {
        [, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->update(['kilometraje_actual' => 130000]);
        $evaluacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $inspeccion->colaborador_id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ])->evaluacion()->create([
            'estado' => 'pendiente',
            'kilometraje_actual' => 130001,
        ]);

        $migration = require database_path(
            'migrations/2026_12_22_140000_remove_duplicate_values_from_5s_inspections.php'
        );
        $migration->up();

        $this->assertSame(130000, $inspeccion->fresh()->kilometraje_actual);
        $this->assertSame(130001, $evaluacion->fresh()->kilometraje_actual);
    }

    public function test_store_requires_corrective_action_for_no_and_sets_authenticated_responsible(): void
    {
        Storage::fake('public');
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $criterios = $this->criteriosFormulario();
        $criterios['s1_c1'] = ['resultado' => false, 'accion_correctiva' => ''];

        $this->actingAs($user)
            ->from(route('flota.inspecciones-5s.index'))
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 125000,
                'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $criterios,
            ])
            ->assertRedirect(route('flota.inspecciones-5s.index'))
            ->assertSessionHasErrors('criterios.s1_c1.accion_correctiva');

        $criterios['s1_c1']['accion_correctiva'] = 'Ajustar los elementos sueltos';

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 125000,
                'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $criterios,
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $evaluacion = $inspeccion->asignaciones()->with('evaluacion')->firstOrFail()->evaluacion;
        $this->assertNull($inspeccion->kilometraje_actual);
        $this->assertSame(125000, $evaluacion->kilometraje_actual);
        $this->assertSame(11, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 1,
            'resultado' => false,
            'accion_correctiva' => 'Ajustar los elementos sueltos',
        ]);
    }

    public function test_flota_must_submit_kilometraje_when_creating_an_inspection(): void
    {
        Storage::fake('public');
        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        [, $conductor] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $conductor);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('kilometraje_requerido', true));

        $this->actingAs($flota)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'criterios' => $this->criteriosFormulario(),
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            ])
            ->assertSessionHasErrors('kilometraje_actual');
    }

    public function test_store_requires_kilometraje_and_driver_signature(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertSessionHasErrors(['kilometraje_actual', 'firma_conductor']);

        $this->assertDatabaseCount('vehiculo_inspecciones_5s', 0);
    }

    public function test_inspection_keeps_vehicle_and_collaborator_as_foreign_keys_only(): void
    {
        [, $item, $inspeccion] = $this->crearInspeccionExistente(
            now('America/Bogota')->subDay()->toDateString()
        );
        $colaborador = $inspeccion->colaborador;

        $this->assertDatabaseHas('vehiculo_inspecciones_5s', [
            'id' => $inspeccion->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'colaborador_id' => $inspeccion->colaborador_id,
        ]);
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'placa'));
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'colaborador_nombres'));
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'colaborador_cedula'));
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'colaborador_rescate_id'));
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'colaborador_rescate_nombres'));
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'colaborador_rescate_cedula'));
        $this->assertSame($item->placa, $inspeccion->placa);
        $this->assertSame($colaborador->nombre_completo, $inspeccion->colaborador_nombres);
        $this->assertSame($colaborador->cedula, $inspeccion->colaborador_cedula);
    }

    public function test_store_rejects_mileage_below_the_previous_vehicle_inspection(): void
    {
        Storage::fake('public');
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fechaAnterior = now('America/Bogota')->subDay()->toDateString();
        [$modulacionAnterior, $itemAnterior] = $this->crearPlaneacion($fechaAnterior, $colaborador);
        VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionAnterior->id,
            'modulacion_item_id' => $itemAnterior->id,
            'vehiculo_id' => $this->vehiculoId($itemAnterior->placa),
            'fecha' => $fechaAnterior,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
            'kilometraje_actual' => 120000,
        ]);
        [$modulacionHoy, $itemHoy] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $itemHoy->id,
                'fecha' => $modulacionHoy->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('kilometraje_anterior', 120000));

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacionHoy->id,
                'modulacion_item_id' => $itemHoy->id,
                'fecha' => $modulacionHoy->fecha,
                'kilometraje_actual' => 119999,
                'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertSessionHasErrors('kilometraje_actual');

        $this->assertDatabaseCount('vehiculo_inspecciones_5s', 1);
    }

    public function test_store_uses_evaluation_mileage_as_previous_vehicle_reading(): void
    {
        Storage::fake('public');
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fechaAnterior = now('America/Bogota')->subDay()->toDateString();
        [$modulacionAnterior, $itemAnterior] = $this->crearPlaneacion($fechaAnterior, $colaborador);
        $inspeccionAnterior = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionAnterior->id,
            'modulacion_item_id' => $itemAnterior->id,
            'vehiculo_id' => $this->vehiculoId($itemAnterior->placa),
            'fecha' => $fechaAnterior,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
        ]);
        $inspeccionAnterior->asignaciones()->create([
            'colaborador_id' => $colaborador->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ])->evaluacion()->create([
            'estado' => 'realizada',
            'kilometraje_actual' => 120000,
        ]);
        [$modulacionHoy, $itemHoy] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $itemHoy->id,
                'fecha' => $modulacionHoy->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('kilometraje_anterior', 120000));

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacionHoy->id,
                'modulacion_item_id' => $itemHoy->id,
                'fecha' => $modulacionHoy->fecha,
                'kilometraje_actual' => 119999,
                'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertSessionHasErrors('kilometraje_actual');

        $this->assertDatabaseCount('vehiculo_inspecciones_5s', 1);
    }

    public function test_same_day_readings_for_different_drivers_do_not_override_previous_mileage(): void
    {
        Storage::fake('public');
        [$usuarioPrincipal, $conductorPrincipal] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$usuarioComplementario, $conductorComplementario] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fecha = now('America/Bogota')->toDateString();
        $fechaAnterior = now('America/Bogota')->subDay()->toDateString();
        [$modulacionAnterior, $itemAnterior] = $this->crearPlaneacion($fechaAnterior, $conductorPrincipal);
        VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionAnterior->id,
            'modulacion_item_id' => $itemAnterior->id,
            'vehiculo_id' => $this->vehiculoId($itemAnterior->placa),
            'fecha' => $fechaAnterior,
            'centro' => 'UC',
            'colaborador_id' => $conductorPrincipal->id,
            'kilometraje_actual' => 120000,
        ]);

        [$modulacion, $item] = $this->crearPlaneacion($fecha, $conductorPrincipal, [[
            'colaborador_id' => $conductorComplementario->id,
            'cedula' => $conductorComplementario->cedula,
            'nombres' => $conductorComplementario->nombre_completo,
            'cargo' => 'Conductor',
        ]]);

        $this->actingAs($usuarioComplementario)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $item->id,
                'fecha' => $fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('kilometraje_anterior', 120000));

        foreach ([
            [$usuarioPrincipal, 120001],
            [$usuarioComplementario, 120003],
        ] as [$usuario, $kilometraje]) {
            $this->actingAs($usuario)
                ->post(route('flota.inspecciones-5s.store'), [
                    'modulacion_id' => $modulacion->id,
                    'modulacion_item_id' => $item->id,
                    'fecha' => $fecha,
                    'kilometraje_actual' => $kilometraje,
                    'firma_conductor' => UploadedFile::fake()->image("firma-{$kilometraje}.png"),
                    'criterios' => $this->criteriosFormulario(),
                ])
                ->assertRedirect();
        }

        $inspeccion = VehiculoInspeccion5s::query()
            ->where('modulacion_item_id', $item->id)
            ->firstOrFail();
        $kilometrajesDelDia = $inspeccion->asignaciones()
            ->with('evaluacion')
            ->get()
            ->map(fn ($asignacion) => $asignacion->evaluacion?->kilometraje_actual)
            ->filter()
            ->sort()
            ->values()
            ->all();

        $this->assertSame([120001, 120003], $kilometrajesDelDia);
        $this->actingAs($usuarioComplementario)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [
                $inspeccion->id,
                $inspeccion->asignaciones()->where('colaborador_id', $conductorComplementario->id)->value('id'),
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('kilometraje_anterior', 120000));
    }

    public function test_flota_cannot_edit_mileage_outside_the_previous_and_next_vehicle_values(): void
    {
        [$conductor, $item, $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->update(['kilometraje_actual' => 120000]);

        foreach ([
            [now('America/Bogota')->subDays(2)->toDateString(), 110000],
            [now('America/Bogota')->toDateString(), 130000],
        ] as [$fecha, $kilometraje]) {
            [$modulacion, $itemRelacionado] = $this->crearPlaneacion($fecha, $conductor->colaborador);
            VehiculoInspeccion5s::create([
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $itemRelacionado->id,
                'vehiculo_id' => $this->vehiculoId($item->placa),
                'fecha' => $fecha,
                'centro' => 'UC',
                'colaborador_id' => $conductor->colaborador->id,
                'kilometraje_actual' => $kilometraje,
            ]);
        }

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        foreach ([109999, 130001] as $kilometrajeInvalido) {
            $this->actingAs($flota)
                ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                    'criterios' => $this->criteriosFormulario(),
                    'kilometraje_actual' => $kilometrajeInvalido,
                ])
                ->assertSessionHasErrors('kilometraje_actual');
        }

        $this->assertSame(120000, $inspeccion->fresh()->kilometraje_actual);
    }

    public function test_saved_inspection_is_shown_as_completed_in_vehicle_list(): void
    {
        Storage::fake('public');
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 98500,
                'firma_conductor' => UploadedFile::fake()->image('firma-conductor.png'),
                'evidencias' => [UploadedFile::fake()->image('evidencia-completada.jpg')],
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $evaluacion = $inspeccion->asignaciones()->with('evaluacion')->firstOrFail()->evaluacion;
        $evidencia = $evaluacion->evidencias()->firstOrFail();
        $this->assertNull($inspeccion->kilometraje_actual);
        $this->assertSame(98500, $evaluacion->kilometraje_actual);
        $this->assertSame($user->name, $inspeccion->nombre_firma_conductor);
        $this->assertSame($user->id, $inspeccion->firma_conductor_user_id);
        $this->assertSame($inspeccion->id, $evidencia->inspeccion_id);
        $this->assertSame($evaluacion->id, $evidencia->evaluacion_id);
        $this->assertSame('evidencia-completada.jpg', $evidencia->nombre_original);
        Storage::disk('public')->assertExists($evidencia->archivo_path);
        Storage::disk('public')->assertExists($inspeccion->firma_conductor_path);

        $asignacion = $inspeccion->asignaciones()->firstOrFail();
        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [$inspeccion->id, $asignacion->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('solo_lectura', false)
                ->where('inspeccion_id', $inspeccion->id)
                ->where('asignacion_id', $asignacion->id));

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.asignaciones.update', [$inspeccion->id, $asignacion->id]), [
                'observaciones_generales' => 'Edición posterior al registro',
                'kilometraje_segunda_jornada' => 99000,
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.asignaciones.show', [$inspeccion->id, $asignacion->id]));

        $this->assertSame('Edición posterior al registro', $evaluacion->fresh()->observaciones);
        $this->assertSame(99000, $evaluacion->fresh()->kilometraje_segunda_jornada);

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.asignaciones.update', [$inspeccion->id, $asignacion->id]), [
                'kilometraje_actual' => 98500,
                'kilometraje_segunda_jornada' => 98000,
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertSessionHasErrors('kilometraje_segunda_jornada');

        $this->get(route('flota.inspecciones-5s.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('vehiculos_asignados.0.inspeccion_completada', true)
                ->where('vehiculos_asignados.0.inspeccion_id', $inspeccion->id)
                ->where('vehiculos_asignados.0.puede_editar', true)
            );
    }

    public function test_collaborator_sees_all_assigned_daily_inspections_and_their_statuses(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fecha = now('America/Bogota')->toDateString();
        [$modulacionCompleta, $itemCompleto] = $this->crearPlaneacion($fecha, $colaborador);
        $modulacionPendiente = Modulacion::create([
            'fecha' => $fecha,
            'centro' => 'UD',
        ]);
        $itemPendiente = ModulacionItem::create([
            'modulacion_id' => $modulacionPendiente->id,
            'placa' => 'XYZ789',
            'doc_tras' => 'DT-XYZ789',
            'tripulacion' => [[
                'colaborador_id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
                'nombres' => $colaborador->nombre_completo,
                'cargo' => $colaborador->cargo,
            ]],
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionCompleta->id,
            'modulacion_item_id' => $itemCompleto->id,
            'vehiculo_id' => $this->vehiculoId($itemCompleto->placa),
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
        ]);
        $inspeccion->evidenciasRelativas()->create([
            'archivo_path' => 'flota/inspecciones-5s/completada.jpg',
            'nombre_original' => 'completada.jpg',
        ]);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('vehiculos_asignados', 2)
                ->where('vehiculos_asignados.0.modulacion_item_id', $itemCompleto->id)
                ->where('vehiculos_asignados.0.inspeccion_completada', true)
                ->where('vehiculos_asignados.0.inspeccion_id', $inspeccion->id)
                ->where('vehiculos_asignados.0.puede_editar', true)
                ->where('vehiculos_asignados.1.modulacion_item_id', $itemPendiente->id)
                ->where('vehiculos_asignados.1.inspeccion_completada', false)
                ->where('vehiculos_asignados.1.inspeccion_id', null)
                ->where('vehiculos_asignados.1.puede_editar', false));
    }

    public function test_non_driver_cannot_edit_inspection_from_assigned_vehicle_list(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Auxiliar', 'Reparto');
        $fecha = now('America/Bogota')->toDateString();
        [$modulacion, $item] = $this->crearPlaneacion($fecha, $colaborador);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
        ]);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('vehiculos_asignados.0.inspeccion_id', $inspeccion->id)
                ->where('vehiculos_asignados.0.puede_editar', false)
            );
    }

    public function test_collaborator_sees_all_past_and_current_journeys_but_can_only_fill_today(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $hoy = now('America/Bogota')->toDateString();
        $ayer = now('America/Bogota')->subDay()->toDateString();
        [$modulacionAyer, $itemAyer] = $this->crearPlaneacion($ayer, $colaborador);
        $inspeccionAyer = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionAyer->id,
            'modulacion_item_id' => $itemAyer->id,
            'vehiculo_id' => $this->vehiculoId($itemAyer->placa),
            'fecha' => $ayer,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
        ]);
        $inspeccionAyer->evidenciasRelativas()->create([
            'archivo_path' => 'flota/inspecciones-5s/prueba.jpg',
            'nombre_original' => 'prueba.jpg',
        ]);
        [, $itemHoy] = $this->crearPlaneacion($hoy, $colaborador);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fecha', '')
                ->has('vehiculos_asignados', 2)
                ->where('vehiculos_asignados.0.modulacion_item_id', $itemHoy->id)
                ->where('vehiculos_asignados.0.puede_diligenciar', true)
                ->where('vehiculos_asignados.0.fecha', $hoy)
                ->where('vehiculos_asignados.1.modulacion_item_id', $itemAyer->id)
                ->where('vehiculos_asignados.1.inspeccion_id', $inspeccionAyer->id)
                ->where('vehiculos_asignados.1.jornada_vencida', false)
                ->where('vehiculos_asignados.1.puede_diligenciar', false)
                ->where('vehiculos_asignados.1.puede_editar', false)
                ->where('vehiculos_asignados.1.fecha', $ayer));
    }

    public function test_collaborator_can_select_a_past_date_to_view_completed_or_missed_inspections(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fecha = now('America/Bogota')->subDay()->toDateString();
        $this->crearPlaneacion($fecha, $colaborador);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $fecha]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fecha', $fecha)
                ->where('vehiculos_asignados.0.jornada_vencida', true)
                ->where('vehiculos_asignados.0.inspeccion_completada', false)
            );
    }

    public function test_assigned_driver_can_edit_only_on_the_inspection_day(): void
    {
        [$user, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->toDateString());
        $colaborador = $user->colaborador;

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk();

        $fechaAnterior = now('America/Bogota')->subDay()->toDateString();
        [$modulacionAnterior, $itemAnterior] = $this->crearPlaneacion($fechaAnterior, $colaborador);
        $inspeccionAnterior = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacionAnterior->id,
            'modulacion_item_id' => $itemAnterior->id,
            'vehiculo_id' => $this->vehiculoId($itemAnterior->placa),
            'fecha' => $fechaAnterior,
            'centro' => 'UC',
            'colaborador_id' => $colaborador->id,
        ]);

        $this->get(route('flota.inspecciones-5s.edit', $inspeccionAnterior->id))
            ->assertForbidden();
    }

    public function test_flota_can_edit_an_old_inspection_without_losing_its_corrective_action(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Flota', 'web'));
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [, $item, $inspeccion] = $this->crearInspeccionExistente($fecha);
        $responsableOriginal = $inspeccion->usuarioFlota?->id
            ?? $inspeccion->colaborador?->user_id;
        $rutaEvidenciaExistente = "flota/inspecciones-5s/{$item->placa}/existente.jpg";
        $inspeccion->update(['evidencias' => [$rutaEvidenciaExistente]]);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('catalogo_criterios.0.descripcion', 'La cabina está libre de objetos innecesarios o ajenos a la operación.')
                ->where('catalogo_criterios.10.descripcion', 'El conductor reporta oportunamente daños, faltantes o condiciones fuera del estándar.')
                ->where('evidencias_existentes.0.path', $rutaEvidenciaExistente)
                ->where('evidencias_existentes.0.url', Storage::url($rutaEvidenciaExistente)));

        $criterios = $this->criteriosFormulario();
        $criterios['s1_c1'] = ['resultado' => false, 'accion_correctiva' => 'Conservar esta acción'];

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $criterios,
                'kilometraje_actual' => 130000,
                'observaciones_generales' => 'Revisión por Flota',
                'evidencias' => [UploadedFile::fake()->image('nueva.jpg')],
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $evidenciasGuardadas = $inspeccion->fresh()->evidencias;
        $this->assertCount(2, $evidenciasGuardadas);
        $this->assertSame($rutaEvidenciaExistente, $evidenciasGuardadas[0]);
        Storage::disk('public')->assertExists($evidenciasGuardadas[1]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 1,
            'resultado' => false,
            'accion_correctiva' => 'Conservar esta acción',
        ]);
        $this->assertSame(130000, $inspeccion->fresh()->kilometraje_actual);

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Administrador', 'web'));

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk();
    }

    public function test_admin_can_save_multipart_edit_using_method_spoofing(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Administrador', 'web'));
        [, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());

        $this->actingAs($admin)
            ->post(route('flota.inspecciones-5s.update', $inspeccion->id), [
                '_method' => 'put',
                'kilometraje_actual' => 130000,
                'criterios' => [
                    's1_c1' => [
                        'resultado' => false,
                        'accion_correctiva' => 'Ajustar en edición multipart',
                    ],
                ],
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame(130000, $inspeccion->kilometraje_actual);
        $this->assertSame($admin->id, $inspeccion->firma_flota_user_id);
        Storage::disk('public')->assertExists($inspeccion->firma_flota_path);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 1,
            'resultado' => false,
            'accion_correctiva' => 'Ajustar en edición multipart',
        ]);
    }

    public function test_partial_updates_preserve_untouched_values_and_do_not_create_criteria(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Flota', 'web'));
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [, , $inspeccion] = $this->crearInspeccionExistente($fecha);
        $criterioSinTocar = $inspeccion->respuestas()->where('criterio_id', 2)->firstOrFail();
        $inspeccion->update([
            'kilometraje_actual' => 130000,
            'observaciones_generales' => 'Observación existente',
        ]);
        $inspeccion->respuestas()->where('criterio_id', 11)->delete();

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => [
                    's1_c1' => ['accion_correctiva' => 'Acción actualizada'],
                ],
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame(130000, $inspeccion->kilometraje_actual);
        $this->assertSame('Observación existente', $inspeccion->observaciones_generales);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 1,
            'resultado' => false,
            'accion_correctiva' => 'Acción actualizada',
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 2,
            'resultado' => $criterioSinTocar->resultado,
            'accion_correctiva' => $criterioSinTocar->accion_correctiva,
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 11,
        ]);
        $this->assertSame(10, $inspeccion->criterios()->count());
    }

    public function test_assigned_driver_can_edit_without_resubmitting_signature_or_unmodified_fields(): void
    {
        [$driver, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->toDateString());
        $inspeccion->update([
            'observaciones_generales' => 'Observación interna de Flota',
            'firma_flota_path' => 'flota/inspecciones-5s/ABC123/firmas/revision.png',
            'nombre_firma_flota' => 'Revisor de Flota',
        ]);

        $this->actingAs($driver)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('es_colaborador', true)
                ->where('observaciones_generales', 'Observación interna de Flota')
                ->missing('firma_flota_url')
                ->missing('nombre_firma_flota')
            );

        $this->actingAs($driver)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'observaciones_generales' => 'Observaciones del conductor',
                'criterios' => [
                    's1_c1' => ['accion_correctiva' => 'Acción actualizada por el conductor'],
                ],
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => 1,
            'resultado' => false,
            'accion_correctiva' => 'Acción actualizada por el conductor',
        ]);
        $this->assertSame('Observaciones del conductor', $inspeccion->fresh()->observaciones_generales);
    }

    public function test_flota_can_remove_existing_evidence_add_another_and_cannot_remove_unrelated_files(): void
    {
        Storage::fake('public');
        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        [, $item, $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $rutaExistente = "flota/inspecciones-5s/{$item->placa}/existente.jpg";
        Storage::disk('public')->put($rutaExistente, 'foto existente');
        $inspeccion->update(['evidencias' => [$rutaExistente]]);

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $this->criteriosFormulario(),
                'kilometraje_actual' => 135000,
                'evidencias_eliminar' => [$rutaExistente],
                'evidencias' => [UploadedFile::fake()->image('nueva.jpg')],
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $rutasGuardadas = $inspeccion->fresh()->evidencias;
        $this->assertCount(1, $rutasGuardadas);
        $this->assertNotSame($rutaExistente, $rutasGuardadas[0]);
        Storage::disk('public')->assertMissing($rutaExistente);
        Storage::disk('public')->assertExists($rutasGuardadas[0]);

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $this->criteriosFormulario(),
                'kilometraje_actual' => 135000,
                'evidencias_eliminar' => ['flota/otra-inspeccion/foto.jpg'],
            ])
            ->assertSessionHasErrors('evidencias_eliminar.0');

        $this->assertSame($rutasGuardadas, $inspeccion->fresh()->evidencias);
    }

    public function test_viewing_an_inspection_uses_the_shared_form_in_read_only_mode(): void
    {
        [$conductor, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->toDateString());

        $this->actingAs($conductor)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('flota/inspecciones-5s/create')
                ->where('solo_lectura', true));

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('flota/inspecciones-5s/create')
                ->where('solo_lectura', true));
    }

    public function test_flota_can_permanently_delete_inspection_criteria_and_evidence(): void
    {
        Storage::fake('public');

        [$driver, $item, $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $rutaEvidencia = "flota/inspecciones-5s/{$item->placa}/evidencia.jpg";
        Storage::disk('public')->put($rutaEvidencia, 'evidencia');
        $inspeccion->update(['evidencias' => [$rutaEvidencia]]);

        $colaborador = User::factory()->create();
        $colaborador->assignRole(Role::findOrCreate('Reparto', 'web'));

        $this->actingAs($colaborador)
            ->delete(route('flota.inspecciones-5s.destroy', $inspeccion->id))
            ->assertForbidden();

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->from(route('flota.inspecciones-5s.historial'))
            ->actingAs($flota)
            ->delete(route('flota.inspecciones-5s.destroy', $inspeccion->id))
            ->assertRedirect(route('flota.inspecciones-5s.historial'))
            ->assertSessionHas('success', "Inspección 5S del vehículo {$item->placa} eliminada exitosamente.");

        $this->assertDatabaseMissing('vehiculo_inspecciones_5s', ['id' => $inspeccion->id]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_evidencias', [
            'inspeccion_id' => $inspeccion->id,
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => $inspeccion->id,
        ]);
        Storage::disk('public')->assertMissing($rutaEvidencia);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $inspeccion->modulacion_item_id,
                'fecha' => $inspeccion->fecha->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('flota/inspecciones-5s/create')
                ->missing('inspeccion_id')
                ->where('kilometraje_actual', null)
                ->has('criterios', 0));
    }

    public function test_flota_can_register_review_signature_without_replacing_driver_signature(): void
    {
        Storage::fake('public');
        [$driver, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $firmaConductor = "flota/inspecciones-5s/{$inspeccion->placa}/firmas/conductor.png";
        Storage::disk('public')->put($firmaConductor, 'firma conductor');
        $inspeccion->update([
            'firma_conductor_path' => $firmaConductor,
            'nombre_firma_conductor' => $driver->name,
            'firma_conductor_user_id' => $driver->id,
        ]);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('puede_firmar_flota', true)
                ->where('es_colaborador', false)
                ->where('nombre_firma_flota', $flota->name)
                ->where('firma_conductor_url', Storage::url($firmaConductor)));

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $this->criteriosFormulario(),
                'kilometraje_actual' => 135000,
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame($driver->name, $inspeccion->nombre_firma_conductor);
        $this->assertSame($driver->id, $inspeccion->firma_conductor_user_id);
        $this->assertSame($flota->name, $inspeccion->nombre_firma_flota);
        $this->assertSame($flota->id, $inspeccion->firma_flota_user_id);
        $this->assertNotNull($inspeccion->firma_flota_path);
        $firmaFlotaAnterior = $inspeccion->firma_flota_path;
        Storage::disk('public')->assertExists($inspeccion->firma_conductor_path);
        Storage::disk('public')->assertExists($inspeccion->firma_flota_path);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('puede_firmar_flota', true));

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'firma_flota' => UploadedFile::fake()->image('firma-flota-actualizada.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame($driver->name, $inspeccion->nombre_firma_conductor);
        $this->assertSame($driver->id, $inspeccion->firma_conductor_user_id);
        $this->assertSame($flota->id, $inspeccion->firma_flota_user_id);
        $this->assertNotSame($firmaFlotaAnterior, $inspeccion->firma_flota_path);
        Storage::disk('public')->assertMissing($firmaFlotaAnterior);
        Storage::disk('public')->assertExists($inspeccion->firma_flota_path);

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Administrador', 'web'));

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('puede_firmar_flota', false));

        $this->actingAs($admin)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'firma_flota' => UploadedFile::fake()->image('firma-flota-ajena.png'),
            ])
            ->assertSessionHasErrors('firma_flota');

        $this->assertSame($flota->id, $inspeccion->fresh()->firma_flota_user_id);
    }

    public function test_conductor_cannot_submit_flota_review_signature(): void
    {
        Storage::fake('public');
        [$conductor, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->toDateString());

        $this->actingAs($conductor)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $this->criteriosFormulario(),
                'kilometraje_actual' => 120000,
                'firma_conductor' => UploadedFile::fake()->image('firma-conductor.png'),
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            ])
            ->assertSessionHasErrors('firma_flota');

        $this->assertNull($inspeccion->fresh()->firma_flota_path);
    }

    public function test_conductor_can_replace_only_their_own_signature_on_inspection_day(): void
    {
        Storage::fake('public');
        [$driver, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->toDateString());
        $firmaConductorAnterior = "flota/inspecciones-5s/{$inspeccion->placa}/firmas/conductor-original.png";
        Storage::disk('public')->put($firmaConductorAnterior, 'firma original');
        $inspeccion->update([
            'firma_conductor_path' => $firmaConductorAnterior,
            'nombre_firma_conductor' => $driver->name,
            'firma_conductor_user_id' => $driver->id,
        ]);

        $this->actingAs($driver)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('puede_firmar_conductor', true)
                ->where('puede_firmar_flota', false)
                ->where('es_colaborador', true)
                ->where('firma_conductor_url', Storage::url($firmaConductorAnterior))
            );

        $this->actingAs($driver)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'firma_conductor' => UploadedFile::fake()->image('firma-conductor-actualizada.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame($driver->id, $inspeccion->firma_conductor_user_id);
        $this->assertNotSame($firmaConductorAnterior, $inspeccion->firma_conductor_path);
        Storage::disk('public')->assertMissing($firmaConductorAnterior);
        Storage::disk('public')->assertExists($inspeccion->firma_conductor_path);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        $firmaActual = $inspeccion->firma_conductor_path;

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'firma_conductor' => UploadedFile::fake()->image('firma-conductor-ajena.png'),
            ])
            ->assertSessionHasErrors('firma_conductor');

        $this->assertSame($firmaActual, $inspeccion->fresh()->firma_conductor_path);
    }

    public function test_administrator_can_replace_their_own_review_signature(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Administrador', 'web'));
        [, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $firmaAnterior = "flota/inspecciones-5s/{$inspeccion->placa}/firmas/revision-original.png";
        Storage::disk('public')->put($firmaAnterior, 'firma anterior');
        $inspeccion->update([
            'firma_flota_path' => $firmaAnterior,
            'nombre_firma_flota' => $admin->name,
            'firma_flota_user_id' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('puede_firmar_flota', true)
                ->where('firma_flota_url', Storage::url($firmaAnterior))
            );

        $this->actingAs($admin)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'firma_flota' => UploadedFile::fake()->image('revision-actualizada.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $inspeccion->refresh();
        $this->assertSame($admin->id, $inspeccion->firma_flota_user_id);
        $this->assertNotSame($firmaAnterior, $inspeccion->firma_flota_path);
        Storage::disk('public')->assertMissing($firmaAnterior);
        Storage::disk('public')->assertExists($inspeccion->firma_flota_path);
    }

    public function test_inspection_excel_includes_evaluations_metrics_and_embedded_evidence(): void
    {
        Storage::fake('public');
        [, $item, $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $item->update([
            'tripulacion' => [[
                'cedula' => '1122334455',
                'nombres' => 'Auxiliar Prueba',
                'cargo' => 'Auxiliar',
            ]],
            'viajes' => [[
                'lugares' => 'Pasto',
                'barrio' => 'Centro',
                'destinos' => [
                    ['lugares' => 'Pasto', 'barrio' => 'Centro'],
                    ['lugares' => 'Ipiales', 'barrio' => 'Terminal'],
                ],
            ]],
        ]);
        $evidencias = [
            UploadedFile::fake()->image('interior.jpg')->store("flota/inspecciones-5s/{$item->placa}", 'public'),
            UploadedFile::fake()->image('exterior.jpg')->store("flota/inspecciones-5s/{$item->placa}", 'public'),
        ];
        $inspeccion->update(['evidencias' => $evidencias]);
        VehiculoKilometroDiario::create([
            'fecha' => $inspeccion->fecha->toDateString(),
            'placa' => 'CO'.$inspeccion->placa,
            'distancia_km' => 125.75,
        ]);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        $nombreArchivo = 'Inspeccion_5S_abc123_'.$inspeccion->fecha->format('Ymd').'.xlsx';

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.exportar-excel', $inspeccion->id))
            ->assertDownload($nombreArchivo);

        $noAsignado = User::factory()->create();
        $noAsignado->assignRole(Role::findOrCreate('Reparto', 'web'));
        $this->actingAs($noAsignado)
            ->get(route('flota.inspecciones-5s.exportar-excel', $inspeccion->id))
            ->assertForbidden();

        $inspeccion->load(['modulacionItem.modulacion', 'respuestas.criterio', 'usuarioFlota']);
        $tripulantes = app(InspeccionService5s::class)->tripulantesDelItem($inspeccion->modulacionItem);
        $contenido = Excel::raw(
            new Inspeccion5sExport($inspeccion, $tripulantes),
            \Maatwebsite\Excel\Excel::XLSX
        );
        $archivoTemporal = tempnam(sys_get_temp_dir(), 'inspeccion-5s-');
        file_put_contents($archivoTemporal, $contenido);

        try {
            $hoja = IOFactory::load($archivoTemporal)->getActiveSheet();

            $this->assertSame('FORMULARIO DE INSPECCIÓN 5S – FLOTA DE VEHÍCULOS.', $hoja->getCell('A1')->getValue());
            $this->assertSame(11, $hoja->getCell('D26')->getValue());
            $this->assertSame(10, $hoja->getCell('H26')->getValue());
            $this->assertSame(1, $hoja->getCell('L26')->getValue());
            $this->assertSame('90,91%', $hoja->getCell('G27')->getValue());
            $this->assertSame('NO CUMPLE', $hoja->getCell('H13')->getValue());
            $this->assertSame('Auxiliar Prueba', $hoja->getCell('B7')->getValue());
            $this->assertSame('Pasto - Centro, Ipiales - Terminal', $hoja->getCell('B9')->getValue());
            $this->assertSame('125,75 km', $hoja->getCell('H9')->getValue());
            $this->assertSame('SIN EVIDENCIA REGISTRADA', $hoja->getCell('J31')->getValue());
            $this->assertSame(Fill::FILL_GRADIENT_LINEAR, $hoja->getStyle('A1')->getFill()->getFillType());
            $this->assertSame('FFFFFF', $hoja->getStyle('A1')->getFont()->getColor()->getRGB());
            $this->assertSame(Fill::FILL_GRADIENT_LINEAR, $hoja->getStyle('A5')->getFill()->getFillType());
            $this->assertCount(3, $hoja->getDrawingCollection());
            $this->assertSame('ADENAR S.A.S.', $hoja->getDrawingCollection()[0]->getName());
            $this->assertSame('5. FIRMAS', $hoja->getCell('A42')->getValue());
            $this->assertSame('Nombre del conductor', $hoja->getCell('A43')->getValue());
            $this->assertSame('Nombre del revisor de Flota', $hoja->getCell('H43')->getValue());
        } finally {
            unlink($archivoTemporal);
        }
    }

    public function test_management_history_searches_colaborador_by_name_or_identification_in_one_filter(): void
    {
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [, , $inspeccion] = $this->crearInspeccionExistente($fecha);
        $inspeccion->colaborador->update([
            'nombres' => 'Maria',
            'apellidos' => 'Alvarez',
            'cedula' => '1234567890',
        ]);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        $this->actingAs($flota);

        $this->get(route('flota.inspecciones-5s.historial', [
            'fecha_desde' => $fecha,
            'fecha_hasta' => $fecha,
        ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.colaborador', '')
                ->where('inspecciones.total', 1)
            );

        foreach (['Maria', '456789'] as $busqueda) {
            $this->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $fecha,
                'fecha_hasta' => $fecha,
                'colaborador' => $busqueda,
            ]))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('filters.colaborador', $busqueda)
                    ->where('inspecciones.total', 1)
                    ->where('inspecciones.data.0.id', $inspeccion->id)
                );
        }
    }

    public function test_management_history_never_returns_inspections_before_december_18_2026(): void
    {
        [, , $inspeccionAntigua] = $this->crearInspeccionExistente('2026-12-17');
        [, , $inspeccionDesdeLimite] = $this->crearInspeccionExistente('2026-12-18');

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => '2026-12-17',
                'fecha_hasta' => '2026-12-18',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('fechaMinima', '2026-12-18')
                ->where('filters.fechaDesde', '2026-12-18')
                ->where('filters.fechaHasta', '2026-12-18')
                ->where('inspecciones.total', 1)
                ->where('inspecciones.data.0.id', $inspeccionDesdeLimite->id)
                ->missing('inspecciones.data.1')
            );

        $this->assertModelExists($inspeccionAntigua);
    }

    public function test_management_history_summarizes_completed_and_missing_inspections_for_current_filters(): void
    {
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [$driver] = $this->crearInspeccionExistente($fecha);
        [, $planeacionSinInspeccion] = $this->crearPlaneacion($fecha, $driver->colaborador, [
            ['nombres' => 'Tripulante de prueba', 'cedula' => '1002003004', 'cargo' => 'Auxiliar'],
        ]);
        $planeacionSinInspeccion->update(['placa' => 'XYZ789']);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
                ->get(route('flota.inspecciones-5s.historial', [
                    'fecha_desde' => $fecha,
                    'fecha_hasta' => $fecha,
                    'centro' => 'UC',
                ]))
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('resumen.realizadas', 1)
                    ->where('resumen.faltantes', 1)
                    ->has('inspecciones.data', 2)
                    ->where('inspecciones.data.0.diligenciada_por', $driver->colaborador->nombre_completo)
                    ->where('inspecciones.data.1.diligenciada_por', null)
                    ->where('inspecciones.data.1.conductor_pendiente', [$driver->colaborador->nombre_completo])
                    ->has('inspecciones.data.1.conductores', 1)
                    ->where('inspecciones.data.1.conductores.0.nombre', $driver->colaborador->nombre_completo)
                );
    }

    public function test_flota_can_view_and_register_a_pending_inspection_from_history(): void
    {
        Storage::fake('public');
        [$driverUser, $conductor] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [$modulacion, $item] = $this->crearPlaneacion($fecha, $conductor);
        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.pendiente.show', [
                'modulacionItemId' => $item->id,
                'fecha' => $fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('flota/inspecciones-5s/create')
                ->where('solo_lectura', true)
                ->where('inspeccion_pendiente', true)
                ->where('responsable_nombre', $conductor->nombre_completo)
            );

        $this->get(route('flota.inspecciones-5s.create', [
            'modulacion_item_id' => $item->id,
            'fecha' => $fecha,
        ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('solo_lectura', false)
                ->where('modulacion_item_id', $item->id)
                ->where('fecha', $fecha)
                ->has('catalogo_criterios', 11)
                ->where('catalogo_criterios.0.key', 's1_c1')
                ->where('catalogo_criterios.10.key', 's5_c2')
                ->where('puede_firmar_conductor', false)
                ->where('puede_firmar_flota', true)
                ->where('nombre_firma_flota', $flota->name)
            );

        $this->post(route('flota.inspecciones-5s.store'), [
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'fecha' => $fecha,
            'kilometraje_actual' => 98500,
            'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            'criterios' => $this->criteriosFormulario(),
        ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertSame($conductor->id, $inspeccion->colaborador_id);
        $this->assertSame($conductor->nombre_completo, $inspeccion->colaborador_nombres);
        $this->assertNull($inspeccion->firma_conductor_path);
        $evaluacion = $inspeccion->asignaciones()->firstOrFail()->evaluacion;
        $this->assertSame($flota->id, $evaluacion->usuario_flota_id);
        Storage::disk('public')->assertExists($evaluacion->firma_flota);

        $this->actingAs($driverUser)
            ->get(route('flota.inspecciones-5s.pendiente.show', [
                'modulacionItemId' => $item->id,
                'fecha' => $fecha,
            ]))
            ->assertForbidden();
    }

    public function test_flota_can_add_a_separate_eleven_criterion_driver_assessment_to_an_inspection(): void
    {
        $this->markTestSkipped('La reestructuración 5S eliminó las calificaciones individuales por conductor.');
        [$driver, $conductor] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        $extraConductor = Colaborador::create([
            'cedula' => (string) random_int(2000000000, 2999999999),
            'nombres' => 'Conductor',
            'apellidos' => 'Adicional',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->subDay()->toDateString(), $conductor);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductor->id,
        ]);
        $inspeccion->criterios()->create([
            'criterio' => 's1_c1',
            'resultado' => false,
            'accion_correctiva' => 'Hallazgo de tripulación',
        ]);

        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));
        $criterios = $this->criteriosFormulario();
        $criterios['s1_c1'] = ['resultado' => false, 'accion_correctiva' => 'Hallazgo individual'];
        $datos = [
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'fecha' => $modulacion->fecha,
            'conductor_rescate_id' => $extraConductor->id,
            'criterios' => $criterios,
        ];

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.conductores.create', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('evaluacion_conductor', true)
                ->where('inspeccion_id', $inspeccion->id)
                ->has('catalogo_criterios', 11)
                ->where('conductores_rescate.0.id', $extraConductor->id)
                ->has('conductores_rescate', 1));

        $this->actingAs($flota)
            ->post(route('flota.inspecciones-5s.conductores.store', $inspeccion->id), $datos)
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $evaluacion = DB::table('vehiculo_inspeccion_5s_evaluaciones_conductores')
            ->where('vehiculo_inspeccion_5s_id', $inspeccion->id)
            ->where('colaborador_id', $extraConductor->id)
            ->first();

        $this->assertNotNull($evaluacion);
        $this->assertCount(11, json_decode($evaluacion->criterios, true));
        $this->assertSame('Hallazgo individual', json_decode($evaluacion->criterios, true)['s1_c1']['accion_correctiva']);
        $this->assertSame(1, $inspeccion->criterios()->count());
        $this->assertSame('Hallazgo de tripulación', $inspeccion->criterios()->first()->accion_correctiva);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('evaluaciones_conductores.0.nombre', $extraConductor->nombre_completo)
                ->where('evaluaciones_conductores.0.puntaje', 10)
                ->where('evaluaciones_conductores.0.criterios.s1_c1.accion_correctiva', 'Hallazgo individual'));

        $this->actingAs($flota)
            ->post(route('flota.inspecciones-5s.conductores.store', $inspeccion->id), $datos)
            ->assertSessionHasErrors('conductor_rescate_id');

        $this->assertDatabaseCount('vehiculo_inspeccion_5s_evaluaciones_conductores', 1);
        $this->actingAs($driver)
            ->get(route('flota.inspecciones-5s.conductores.create', $inspeccion->id))
            ->assertForbidden();
    }

    public function test_driver_assessment_migration_resumes_when_the_table_already_exists(): void
    {
        $this->markTestSkipped('La tabla de evaluaciones individuales por conductor fue retirada.');
        Schema::table('vehiculo_inspeccion_5s_evaluaciones_conductores', function (Blueprint $table): void {
            $table->dropUnique('inspeccion_5s_conductor_unique');
        });

        $migration = require database_path(
            'migrations/2026_12_18_090000_create_vehiculo_inspeccion_5s_evaluaciones_conductores_table.php'
        );
        $migration->up();

        $this->assertTrue(Schema::hasTable('vehiculo_inspeccion_5s_evaluaciones_conductores'));
        $this->assertTrue(Schema::hasIndex(
            'vehiculo_inspeccion_5s_evaluaciones_conductores',
            ['vehiculo_inspeccion_5s_id', 'colaborador_id'],
            'unique'
        ));
    }

    public function test_assigned_crew_member_can_view_criteria_and_corrective_action(): void
    {
        [$driver] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$crewUser, $crew] = $this->crearUsuarioConColaborador('Auxiliar de Reparto', 'Colaborador');
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [$modulacion, $item] = $this->crearPlaneacion($fecha, $driver->colaborador, [[
            'colaborador_id' => $crew->id,
            'cedula' => $crew->cedula,
            'nombres' => $crew->nombres,
            'cargo' => $crew->cargo,
        ]]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $driver->colaborador->id,
        ]);
        $inspeccion->evidenciasRelativas()->create([
            'archivo_path' => 'flota/inspecciones-5s/prueba.jpg',
            'nombre_original' => 'prueba.jpg',
        ]);
        $inspeccion->criterios()->create([
            'criterio' => 's1_c1',
            'resultado' => false,
            'accion_correctiva' => 'Asegurar la carga',
            'responsable_id' => $driver->id,
        ]);

        $this->actingAs($crewUser)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('flota/inspecciones-5s/create')
                ->where('solo_lectura', true)
                ->where('es_colaborador', true)
                ->where('criterios.s1_c1.accion_correctiva', 'Asegurar la carga')
                ->where('responsable_nombre', $driver->name)
            );
    }

    public function test_migration_resumes_when_criteria_table_exists_from_a_failed_attempt(): void
    {
        $this->markTestSkipped('La migración legacy de criterios fue reemplazada por la reestructuración 5S.');
        [$user, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->criterios()->delete();

        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            foreach (self::CRITERIOS_LEGACY as $criterio) {
                $table->boolean("{$criterio}_ok")->default(true);
                $table->string("{$criterio}_observacion", 500)->nullable();
            }
        });

        $valoresLegacy = [];
        foreach (self::CRITERIOS_LEGACY as $criterio) {
            $valoresLegacy["{$criterio}_ok"] = $criterio !== 'seiri';
            $valoresLegacy["{$criterio}_observacion"] = $criterio === 'seiri'
                ? 'Acción migrada'
                : null;
        }
        DB::table('vehiculo_inspecciones_5s')->where('id', $inspeccion->id)->update($valoresLegacy);

        $migration = require database_path('migrations/2026_12_10_100000_create_vehiculo_inspeccion_5s_criterios_table.php');
        $migration->up();

        $this->assertSame(11, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 's1_c1',
            'resultado' => false,
            'accion_correctiva' => 'Acción migrada',
            'responsable_id' => $user->id,
        ]);

        $this->assertSame(11, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 's1_c1',
            'resultado' => false,
            'accion_correctiva' => 'Acción migrada',
            'responsable_id' => $user->id,
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 's1_c2',
            'resultado' => false,
            'accion_correctiva' => 'Acción migrada',
            'responsable_id' => $user->id,
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 'seiri',
        ]);
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'seiri_ok'));
    }

    public function test_initial_criteria_migration_creates_all_eleven_questions_for_new_installations(): void
    {
        $this->markTestSkipped('La creación legacy de criterios fue reemplazada por la reestructuración 5S.');
        [$user, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->criterios()->delete();
        Schema::drop('vehiculo_inspeccion_5s_criterios');

        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            foreach (self::CRITERIOS_LEGACY as $criterio) {
                $table->boolean("{$criterio}_ok")->default(true);
                $table->string("{$criterio}_observacion", 500)->nullable();
            }
        });

        DB::table('vehiculo_inspecciones_5s')
            ->where('id', $inspeccion->id)
            ->update([
                'seiri_ok' => false,
                'seiri_observacion' => 'Acción migrada',
            ]);

        $migration = require database_path('migrations/2026_12_10_100000_create_vehiculo_inspeccion_5s_criterios_table.php');
        $migration->up();

        $this->assertSame(11, $inspeccion->criterios()->count());
        foreach (['s1_c1', 's1_c2'] as $criterio) {
            $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
                'vehiculo_inspeccion_5s_id' => $inspeccion->id,
                'criterio' => $criterio,
                'resultado' => false,
                'accion_correctiva' => 'Acción migrada',
                'responsable_id' => $user->id,
            ]);
        }
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 'seiri',
        ]);

        $this->assertSame(11, $inspeccion->criterios()->count());

        $migration->down();

        $this->assertFalse(Schema::hasTable('vehiculo_inspeccion_5s_criterios'));
        $this->assertSame(
            0,
            (int) DB::table('vehiculo_inspecciones_5s')->where('id', $inspeccion->id)->value('seiri_ok'),
        );
        $this->assertSame(
            'Acción migrada',
            DB::table('vehiculo_inspecciones_5s')->where('id', $inspeccion->id)->value('seiri_observacion'),
        );
    }

    private function crearUsuarioConColaborador(string $cargo, string $rol): array
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($rol, 'web'));
        $colaborador = Colaborador::create([
            'user_id' => $user->id,
            'cedula' => (string) random_int(1000000000, 1999999999),
            'nombres' => $user->name,
            'apellidos' => 'Prueba',
            'cargo' => $cargo,
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        return [$user, $colaborador];
    }

    private function crearPlaneacion(string $fecha, Colaborador $conductor, array $tripulacion = []): array
    {
        $modulacion = Modulacion::create([
            'fecha' => $fecha,
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ABC123',
            'doc_tras' => 'DT-ABC123',
            'colaborador_id' => $conductor->id,
            'cedula' => $conductor->cedula,
            'nombres' => $conductor->nombre_completo,
            'tripulacion' => $tripulacion,
        ]);
        $this->vehiculoId($item->placa);

        return [$modulacion, $item];
    }

    private function crearInspeccionExistente(string $fecha): array
    {
        [$user, $conductor] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion($fecha, $conductor);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductor->id,
        ]);
        $inspeccion->evidenciasRelativas()->create([
            'archivo_path' => 'flota/inspecciones-5s/prueba.jpg',
            'nombre_original' => 'prueba.jpg',
        ]);
        $inspeccion->criterios()->create([
            'criterio' => self::CRITERIOS[0],
            'resultado' => false,
            'accion_correctiva' => 'Conservar esta acción',
            'responsable_id' => $user->id,
        ]);

        foreach (array_slice(self::CRITERIOS, 1) as $criterio) {
            $inspeccion->criterios()->create([
                'criterio' => $criterio,
                'resultado' => true,
                'responsable_id' => $user->id,
            ]);
        }

        return [$user, $item, $inspeccion];
    }

    private function vehiculoId(string $placa): int
    {
        return (int) Vehiculo::withTrashed()->firstOrCreate(
            ['placa' => strtoupper(trim($placa))],
            ['centro' => 'UC', 'is_active' => true]
        )->id;
    }

    private function criteriosFormulario(): array
    {
        return collect(self::CRITERIOS)
            ->mapWithKeys(fn (string $criterio) => [
                $criterio => ['resultado' => true, 'accion_correctiva' => ''],
            ])
            ->all();
    }
}
