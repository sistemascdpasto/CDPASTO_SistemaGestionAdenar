<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sCriterio;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Inspeccion5sConductorRescateTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_assignment_alone_does_not_grant_rescue_access(): void
    {
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate manual');
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);

        $itemPendiente = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'MAN123',
            'doc_tras' => 'DT-MAN123',
            'colaborador_id' => $conductorRuta->id,
            'cedula' => $conductorRuta->cedula,
            'nombres' => $conductorRuta->nombre_completo,
        ]);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorRuta->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRescate->id,
            'tipo' => 'rescate',
            'asignado_en' => now(),
        ]);
        $asignacion->evaluacion()->create(['estado' => 'pendiente']);

        $ids = app(InspeccionService5s::class)
            ->idsItemsPendientesDelRescate($conductorRescate, $modulacion->fecha, 'UC');

        $this->assertNotContains($itemPendiente->id, $ids);
    }

    public function test_each_planned_conductor_has_a_distinct_evaluation_and_edit_permission(): void
    {
        Storage::fake('public');

        $conductorPrincipal = $this->crearConductor('Principal');
        $conductorComplementario = $this->crearConductor('Complementario');
        $conductorTerciario = $this->crearConductor('Terciario');
        $auxiliarConCargoDesactualizado = $this->crearConductor('Auxiliar', 'Conductor');
        $usuarioPrincipal = $this->crearUsuarioConRol('Reparto');
        $usuarioPrincipal->colaborador()->save($conductorPrincipal);
        $usuarioComplementario = $this->crearUsuarioConRol('Reparto');
        $usuarioComplementario->colaborador()->save($conductorComplementario);

        [$modulacion, $item] = $this->crearPlaneacion($conductorPrincipal);
        $item->update([
            'tripulacion' => [
                [
                    'colaborador_id' => $conductorComplementario->id,
                    'cedula' => $conductorComplementario->cedula,
                    'nombres' => $conductorComplementario->nombre_completo,
                    'cargo' => 'Conductor',
                ],
                [
                    'colaborador_id' => $conductorTerciario->id,
                    'cedula' => $conductorTerciario->cedula,
                    'nombres' => $conductorTerciario->nombre_completo,
                    'cargo' => 'Conductor',
                ],
                [
                    'colaborador_id' => $conductorTerciario->id,
                    'cedula' => $conductorTerciario->cedula,
                    'nombres' => $conductorTerciario->nombre_completo,
                    'cargo' => 'Conductor',
                ],
                [
                    'colaborador_id' => $auxiliarConCargoDesactualizado->id,
                    'cedula' => $auxiliarConCargoDesactualizado->cedula,
                    'nombres' => $auxiliarConCargoDesactualizado->nombre_completo,
                    'cargo' => 'Auxiliar',
                ],
            ],
        ]);

        $this->actingAs($usuarioComplementario)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 100000,
                'kilometraje_actual' => 100000,
                'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                'evidencias' => [UploadedFile::fake()->image('evidencia.jpg')],
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertDatabaseCount('vehiculo_inspeccion_5s_asignaciones', 3);
        $this->assertEqualsCanonicalizing(
            [$conductorPrincipal->id, $conductorComplementario->id, $conductorTerciario->id],
            $inspeccion->asignaciones()->pluck('colaborador_id')->all()
        );
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $auxiliarConCargoDesactualizado->id,
        ]);

        $asignacionPrincipal = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorPrincipal->id)
            ->firstOrFail();
        $asignacionComplementario = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorComplementario->id)
            ->firstOrFail();

        $this->assertSame('pendiente', $asignacionPrincipal->evaluacion->estado);
        $this->assertSame('realizada', $asignacionComplementario->evaluacion->estado);
        $this->assertNotSame(
            $asignacionPrincipal->evaluacion->id,
            $asignacionComplementario->evaluacion->id
        );

        $this->actingAs($usuarioPrincipal)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $modulacion->fecha]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos_asignados.0.inspeccion_completada', false)
                ->where('vehiculos_asignados.0.puede_diligenciar', true));

        $this->actingAs($usuarioComplementario)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $modulacion->fecha]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos_asignados.0.inspeccion_completada', true)
                ->where('vehiculos_asignados.0.inspeccion_asignacion_id', $asignacionComplementario->id));

        $this->actingAs($usuarioPrincipal)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [
                $inspeccion->id,
                $asignacionComplementario->id,
            ]))
            ->assertForbidden();

        $this->actingAs($usuarioComplementario)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [
                $inspeccion->id,
                $asignacionComplementario->id,
            ]))
            ->assertOk();

        $flota = $this->crearUsuarioConRol('Flota');
        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [
                $inspeccion->id,
                $asignacionPrincipal->id,
            ]))
            ->assertOk();
    }

    public function test_two_conductors_can_both_complete_the_same_vehicle_inspection_independently(): void
    {
        Storage::fake('public');
        $conductorA = $this->crearConductor('Conductor A');
        $conductorB = $this->crearConductor('Conductor B');
        $usuarioA = $this->crearUsuarioConRol('Reparto');
        $usuarioA->colaborador()->save($conductorA);
        $usuarioB = $this->crearUsuarioConRol('Reparto');
        $usuarioB->colaborador()->save($conductorB);

        [$modulacion, $item] = $this->crearPlaneacion($conductorA);
        $item->update([
            'tripulacion' => [[
                'colaborador_id' => $conductorB->id,
                'cedula' => $conductorB->cedula,
                'nombres' => $conductorB->nombre_completo,
                'cargo' => 'Conductor',
            ]],
        ]);

        foreach ([
            [$usuarioA, $conductorA, 'foto-a.jpg'],
            [$usuarioB, $conductorB, 'foto-b.jpg'],
        ] as [$usuario, $conductor, $foto]) {
            $this->actingAs($usuario)
                ->post(route('flota.inspecciones-5s.store'), [
                    'modulacion_id' => $modulacion->id,
                    'modulacion_item_id' => $item->id,
                    'fecha' => $modulacion->fecha,
                    'kilometraje_actual' => 100000,
                    'firma_conductor' => UploadedFile::fake()->image('firma-'.$conductor->id.'.png'),
                    'evidencias' => [UploadedFile::fake()->image($foto)],
                    'criterios' => $this->criteriosFormulario(),
                ])
                ->assertRedirect();
        }

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $evaluaciones = $inspeccion->asignaciones()
            ->with('evaluacion')
            ->get()
            ->mapWithKeys(fn ($asignacion) => [
                (int) $asignacion->colaborador_id => $asignacion->evaluacion,
            ]);

        $this->assertCount(2, $evaluaciones);
        $this->assertSame('realizada', $evaluaciones[(int) $conductorA->id]->estado);
        $this->assertSame('realizada', $evaluaciones[(int) $conductorB->id]->estado);
        $this->assertCount(1, $evaluaciones[(int) $conductorA->id]->evidencias);
        $this->assertCount(1, $evaluaciones[(int) $conductorB->id]->evidencias);

        $this->actingAs($this->crearUsuarioConRol('Flota'))
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 2)
                ->where('inspecciones.data.0.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.1.conductores.0.estado', 'realizada'));
    }

    public function test_second_conductor_keeps_completed_status_when_it_submits_after_the_first(): void
    {
        Storage::fake('public');
        $conductorA = $this->crearConductor('Conductor primero');
        $conductorB = $this->crearConductor('Conductor segundo');
        $usuarioA = $this->crearUsuarioConRol('Reparto');
        $usuarioA->colaborador()->save($conductorA);
        $usuarioB = $this->crearUsuarioConRol('Reparto');
        $usuarioB->colaborador()->save($conductorB);

        [$modulacion, $item] = $this->crearPlaneacion($conductorA);
        $item->update([
            'tripulacion' => [[
                'colaborador_id' => $conductorB->id,
                'cedula' => $conductorB->cedula,
                'nombres' => $conductorB->nombre_completo,
                'cargo' => 'Conductor',
            ]],
        ]);

        foreach ([$usuarioA, $usuarioB] as $usuario) {
            $this->actingAs($usuario)
                ->post(route('flota.inspecciones-5s.store'), [
                    'modulacion_id' => $modulacion->id,
                    'modulacion_item_id' => $item->id,
                    'fecha' => $modulacion->fecha,
                    'kilometraje_actual' => 100000,
                    'firma_conductor' => UploadedFile::fake()->image('firma.png'),
                    'evidencias' => [UploadedFile::fake()->image('evidencia.jpg')],
                    'criterios' => $this->criteriosFormulario(),
                ])
                ->assertRedirect();
        }

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $estados = $inspeccion->asignaciones()
            ->with('evaluacion')
            ->get()
            ->mapWithKeys(fn ($asignacion) => [
                (int) $asignacion->colaborador_id => $asignacion->evaluacion->estado,
            ]);

        $this->assertSame('realizada', $estados[(int) $conductorA->id]);
        $this->assertSame('realizada', $estados[(int) $conductorB->id]);

        $this->actingAs($this->crearUsuarioConRol('Flota'))
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 2)
                ->where('inspecciones.data.0.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.1.conductores.0.estado', 'realizada'));
    }

    public function test_admin_can_edit_a_rescue_evaluation_checklist_mileage_and_flota_signature(): void
    {
        Storage::fake('public');
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductor = $this->crearConductor('Rescate');
        [$modulacion, $item] = $this->crearPlaneacion($conductor);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductor->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductor->id,
            'tipo' => 'rescate',
            'asignado_en' => now(),
        ]);
        $evaluacion = $asignacion->evaluacion()->create([
            'estado' => 'pendiente',
        ]);
        $criterio = VehiculoInspeccion5sCriterio::query()->where('orden', 1)->firstOrFail();
        $evaluacion->respuestas()->create([
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => $criterio->id,
            'resultado' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [$inspeccion->id, $asignacion->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('solo_lectura', false)
                ->where('es_rescate', true)
                ->where('kilometraje_requerido', false)
                ->where('puede_firmar_flota', true));

        $criterios = $this->criteriosFormulario();
        $criterios['s1_c1'] = ['resultado' => false, 'accion_correctiva' => 'Ajustar la carga'];

        $this->actingAs($admin)
            ->put(route('flota.inspecciones-5s.asignaciones.update', [$inspeccion->id, $asignacion->id]), [
                'criterios' => $criterios,
                'kilometraje_actual' => 125000,
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
            ])
            ->assertRedirect(route('flota.inspecciones-5s.asignaciones.show', [$inspeccion->id, $asignacion->id]));

        $this->assertSame(125000, $evaluacion->fresh()->kilometraje_actual);
        $this->assertNotNull($evaluacion->fresh()->firma_flota);
        Storage::disk('public')->assertExists($evaluacion->fresh()->firma_flota);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'evaluacion_id' => $evaluacion->id,
            'criterio_id' => $criterio->id,
            'resultado' => false,
            'accion_correctiva' => 'Ajustar la carga',
        ]);
    }

    public function test_both_conductors_in_modulation_see_the_same_pending_5s_vehicle(): void
    {
        $conductorPrincipal = $this->crearConductor('Principal');
        $conductorComplementario = $this->crearConductor('Complementario');
        $usuarioPrincipal = $this->crearUsuarioConRol('Reparto');
        $usuarioPrincipal->colaborador()->save($conductorPrincipal);
        $usuarioComplementario = $this->crearUsuarioConRol('Reparto');
        $usuarioComplementario->colaborador()->save($conductorComplementario);

        [$modulacion, $item] = $this->crearPlaneacion($conductorPrincipal);
        $item->update([
            'tripulacion' => [[
                'colaborador_id' => $conductorComplementario->id,
                'cedula' => $conductorComplementario->cedula,
                'nombres' => $conductorComplementario->nombre_completo,
                'cargo' => $conductorComplementario->cargo,
            ]],
        ]);

        $this->actingAs($usuarioPrincipal)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $modulacion->fecha]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('vehiculos_asignados', 1)
                ->where('vehiculos_asignados.0.placa', $item->placa));

        $this->actingAs($usuarioComplementario)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $modulacion->fecha]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('vehiculos_asignados', 1)
                ->where('vehiculos_asignados.0.placa', $item->placa));
    }

    public function test_pending_history_lists_each_unique_planned_driver_and_excludes_auxiliaries(): void
    {
        $flota = $this->crearUsuarioConRol('Flota');
        $conductorPrincipal = $this->crearConductor('Principal');
        $conductorComplementario = $this->crearConductor('Complementario');
        $conductorTerciario = $this->crearConductor('Terciario');
        $auxiliarConCargoDesactualizado = $this->crearConductor('Auxiliar', 'Conductor');
        [$modulacion, $item] = $this->crearPlaneacion($conductorPrincipal);
        $tripulanteTerciario = [
            'colaborador_id' => $conductorTerciario->id,
            'cedula' => $conductorTerciario->cedula,
            'nombres' => $conductorTerciario->nombre_completo,
            'cargo' => 'Conductor',
        ];
        $item->update([
            'tripulacion' => [
                [
                    'colaborador_id' => $conductorComplementario->id,
                    'cedula' => $conductorComplementario->cedula,
                    'nombres' => $conductorComplementario->nombre_completo,
                    'cargo' => 'Conductor',
                ],
                $tripulanteTerciario,
                $tripulanteTerciario,
                [
                    'colaborador_id' => $auxiliarConCargoDesactualizado->id,
                    'cedula' => $auxiliarConCargoDesactualizado->cedula,
                    'nombres' => $auxiliarConCargoDesactualizado->nombre_completo,
                    'cargo' => 'Auxiliar',
                ],
            ],
        ]);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 3)
                ->has('inspecciones.data.0.conductores', 1)
                ->has('inspecciones.data.1.conductores', 1)
                ->has('inspecciones.data.2.conductores', 1)
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorPrincipal->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.nombre', $conductorComplementario->nombre_completo)
                ->where('inspecciones.data.2.conductores.0.nombre', $conductorTerciario->nombre_completo)
                ->where('inspecciones.data.0.conductor_pendiente', [
                    $conductorPrincipal->nombre_completo,
                    $conductorComplementario->nombre_completo,
                    $conductorTerciario->nombre_completo,
                ]));
    }

    public function test_existing_inspection_shows_planned_drivers_without_assignments_as_pending(): void
    {
        $flota = $this->crearUsuarioConRol('Flota');
        $conductorPrincipal = $this->crearConductor('Principal');
        $conductorComplementario = $this->crearConductor('Complementario');
        $conductorTerciario = $this->crearConductor('Terciario');
        [$modulacion, $item] = $this->crearPlaneacion($conductorPrincipal);
        $tripulanteTerciario = [
            'colaborador_id' => $conductorTerciario->id,
            'cedula' => $conductorTerciario->cedula,
            'nombres' => $conductorTerciario->nombre_completo,
            'cargo' => 'Conductor',
        ];
        $item->update([
            'tripulacion' => [
                [
                    'colaborador_id' => $conductorComplementario->id,
                    'cedula' => $conductorComplementario->cedula,
                    'nombres' => $conductorComplementario->nombre_completo,
                    'cargo' => 'Conductor',
                ],
                $tripulanteTerciario,
                $tripulanteTerciario,
            ],
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorPrincipal->id,
        ]);
        $asignacionPrincipal = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorPrincipal->id,
            'tipo' => 'original',
            'asignado_en' => now(),
        ]);
        $asignacionPrincipal->evaluacion()->create(['estado' => 'pendiente']);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 3)
                ->has('inspecciones.data.0.conductores', 1)
                ->has('inspecciones.data.1.conductores', 1)
                ->has('inspecciones.data.2.conductores', 1)
                ->where('inspecciones.data.0.conductores.0.asignacion_id', $asignacionPrincipal->id)
                ->where('inspecciones.data.1.conductores.0.nombre', $conductorComplementario->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.estado', 'pendiente')
                ->where('inspecciones.data.1.conductores.0.asignacion_id', null)
                ->where('inspecciones.data.2.conductores.0.nombre', $conductorTerciario->nombre_completo)
                ->where('inspecciones.data.2.conductores.0.estado', 'pendiente'));
    }

    public function test_rescue_driver_can_view_all_pending_vehicles_in_history_for_the_same_center_and_day(): void
    {
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate');
        $usuarioRescate = $this->crearUsuarioConRol('Reparto');
        $usuarioRescate->colaborador()->save($conductorRescate);

        [$modulacion, $itemAsignado] = $this->crearPlaneacion($conductorRuta);
        $modulacion->novedades()->create([
            'colaborador_id' => $conductorRescate->id,
            'cedula' => $conductorRescate->cedula,
            'nombres' => $conductorRescate->nombre_completo,
            'cargo' => $conductorRescate->cargo,
            'rescate' => true,
        ]);
        $itemPendiente = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'DEF456',
            'doc_tras' => 'DT-DEF456',
            'colaborador_id' => $conductorRuta->id,
            'cedula' => $conductorRuta->cedula,
            'nombres' => $conductorRuta->nombre_completo,
        ]);
        $this->vehiculoId($itemPendiente->placa);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $itemAsignado->id,
            'vehiculo_id' => $this->vehiculoId($itemAsignado->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorRuta->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRescate->id,
            'tipo' => 'RESCATE',
            'asignado_en' => now(),
        ]);
        $asignacion->evaluacion()->create(['estado' => 'pendiente']);

        $this->actingAs($usuarioRescate)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('puedeGestionar', false)
                ->where('inspecciones.total', 3)
                ->where('resumen.faltantes', 3));

        $this->actingAs($usuarioRescate)
            ->get(route('flota.inspecciones-5s.pendiente.show', [
                'modulacionItemId' => $itemPendiente->id,
                'fecha' => $modulacion->fecha,
            ]))
            ->assertOk();
    }

    public function test_admin_can_select_a_registered_rescue_and_diligence_its_pending_vehicle_from_history(): void
    {
        Storage::fake('public');
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate');
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);
        $modulacion->novedades()->create([
            'colaborador_id' => $conductorRescate->id,
            'cedula' => $conductorRescate->cedula,
            'nombres' => $conductorRescate->nombre_completo,
            'cargo' => $conductorRescate->cargo,
            'rescate' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rescates_pendientes', 2)
                ->where('rescates_pendientes.0.vehiculos.0.modulacion_item_id', $item->id)
                ->where('rescates_pendientes.0.vehiculos.0.placa', $item->placa));

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.rescates.create', [
                $conductorRescate->id,
                $item->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('conductor_rescate_id', $conductorRescate->id)
                ->where('responsable_nombre', $conductorRescate->nombre_completo)
                ->where('puede_firmar_flota', true)
                ->where('tripulantes.0.nombres', $conductorRescate->nombre_completo));

        $this->actingAs($admin)
            ->post(route('flota.inspecciones-5s.rescates.store'), [
                'conductor_rescate_id' => $conductorRescate->id,
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 125000,
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
                'evidencias' => [UploadedFile::fake()->image('evidencia.jpg')],
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->where('modulacion_item_id', $item->id)->firstOrFail();
        $asignacionRescate = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorRescate->id)
            ->firstOrFail();
        $evaluacion = $asignacionRescate->evaluacion;

        $this->assertSame($conductorRuta->id, $inspeccion->colaborador_id);
        $this->assertSame('rescate', $asignacionRescate->tipo);
        $this->assertSame('realizada', $evaluacion->estado);
        $this->assertSame(125000, $evaluacion->kilometraje_actual);
        $this->assertSame($admin->id, $evaluacion->usuario_flota_id);
        $this->assertSame($conductorRescate->id, $evaluacion->realizado_por_colaborador_id);
        $this->assertNotNull($evaluacion->firma_flota);
        Storage::disk('public')->assertExists($evaluacion->firma_flota);

        $asignacionOriginal = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorRuta->id)
            ->where('tipo', 'original')
            ->firstOrFail();
        $this->assertNotNull($asignacionOriginal->reemplazado_en);
        $this->assertSame('no_aplica', $asignacionOriginal->evaluacion->estado);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorRescate->nombre_completo)
                ->where('inspecciones.data.0.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.0.conductores.0.puntaje', 11)
                ->where('inspecciones.data.1.conductores.0.nombre', $conductorRuta->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.estado', 'no_aplica')
                ->where('inspecciones.data.1.conductores.0.reemplazado_por', $conductorRescate->nombre_completo));
    }

    public function test_admin_can_select_any_active_conductor_as_manual_rescue(): void
    {
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorNoRescate = $this->crearConductor('No registrado como rescate');
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.rescates.create', [
                $conductorNoRescate->id,
                $item->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('conductor_rescate_id', $conductorNoRescate->id)
                ->where('responsable_nombre', $conductorNoRescate->nombre_completo));

        $this->actingAs($admin)
            ->post(route('flota.inspecciones-5s.rescates.store'), [
                'conductor_rescate_id' => $conductorNoRescate->id,
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 125000,
                'firma_flota' => UploadedFile::fake()->image('firma-flota.png'),
                'evidencias' => [UploadedFile::fake()->image('evidencia.jpg')],
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => VehiculoInspeccion5s::query()->where('modulacion_item_id', $item->id)->value('id'),
            'colaborador_id' => $conductorNoRescate->id,
            'tipo' => 'rescate',
        ]);
    }

    public function test_manual_assignment_without_diligencing_replaces_original_and_keeps_rescue_pending(): void
    {
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductorOriginal = $this->crearConductor('Original');
        $conductorManual = $this->crearConductor('Manual');
        [$modulacion, $item] = $this->crearPlaneacion($conductorOriginal);

        $this->actingAs($admin)
            ->post(route('flota.inspecciones-5s.rescates.asignar'), [
                'conductor_rescate_id' => $conductorManual->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
            ])
            ->assertRedirect(route('flota.inspecciones-5s.historial'));

        $inspeccion = VehiculoInspeccion5s::query()->where('modulacion_item_id', $item->id)->firstOrFail();
        $asignacionOriginal = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorOriginal->id)
            ->firstOrFail();
        $asignacionManual = $inspeccion->asignaciones()
            ->where('colaborador_id', $conductorManual->id)
            ->firstOrFail();

        $this->assertNotNull($asignacionOriginal->reemplazado_en);
        $this->assertSame('no_aplica', $asignacionOriginal->evaluacion->estado);
        $this->assertSame('rescate', $asignacionManual->tipo);
        $this->assertSame('pendiente', $asignacionManual->evaluacion->estado);
        $this->assertSame($modulacion->fecha, $inspeccion->fecha->format('Y-m-d'));

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorOriginal->nombre_completo)
                ->where('inspecciones.data.0.conductores.0.estado', 'no_aplica')
                ->where('inspecciones.data.0.conductores.0.reemplazado_por', $conductorManual->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.nombre', $conductorManual->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.estado', 'pendiente'));
    }

    public function test_manual_assignment_rejects_a_date_that_does_not_match_the_selected_plate(): void
    {
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductorOriginal = $this->crearConductor('Original');
        $conductorManual = $this->crearConductor('Manual');
        [$modulacion, $item] = $this->crearPlaneacion($conductorOriginal);

        $this->actingAs($admin)
            ->post(route('flota.inspecciones-5s.rescates.asignar'), [
                'conductor_rescate_id' => $conductorManual->id,
                'modulacion_item_id' => $item->id,
                'fecha' => now('America/Bogota')->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('fecha');

        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_asignaciones', [
            'colaborador_id' => $conductorManual->id,
        ]);
    }

    public function test_history_does_not_offer_a_vehicle_for_a_rescue_with_a_completed_evaluation(): void
    {
        $admin = $this->crearUsuarioConRol('Administrador');
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate');
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);
        $modulacion->novedades()->create([
            'colaborador_id' => $conductorRescate->id,
            'cedula' => $conductorRescate->cedula,
            'nombres' => $conductorRescate->nombre_completo,
            'cargo' => $conductorRescate->cargo,
            'rescate' => true,
        ]);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorRuta->id,
        ]);
        $asignacionRuta = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRuta->id,
            'tipo' => 'original',
            'asignado_en' => now(),
        ]);
        $asignacionRuta->evaluacion()->create(['estado' => 'pendiente']);
        $asignacionRescate = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRescate->id,
            'tipo' => 'rescate',
            'asignado_en' => now(),
        ]);
        $evaluacionRescate = $asignacionRescate->evaluacion()->create([
            'estado' => 'realizada',
            'fecha_realizacion' => now(),
        ]);
        $evaluacionRescate->evidencias()->create([
            'inspeccion_id' => $inspeccion->id,
            'archivo_path' => 'flota/inspecciones-5s/rescate-completado.jpg',
            'nombre_original' => 'rescate-completado.jpg',
        ]);

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rescates_pendientes', 1)
                ->where('rescates_pendientes.0.id', $conductorRuta->id)
                ->where('rescates_pendientes.0.vehiculos.0.modulacion_item_id', $item->id));

        $this->actingAs($admin)
            ->get(route('flota.inspecciones-5s.rescates.create', [
                $conductorRescate->id,
                $item->id,
            ]))
            ->assertRedirect(route('flota.inspecciones-5s.asignaciones.edit', [
                VehiculoInspeccion5s::query()->where('modulacion_item_id', $item->id)->value('id'),
                $asignacionRescate->id,
            ]));
    }

    public function test_rescue_driver_can_access_all_pending_vehicles_in_the_same_center_and_day(): void
    {
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate');
        [$modulacion, $itemAsignado] = $this->crearPlaneacion($conductorRuta);
        $modulacion->novedades()->create([
            'colaborador_id' => $conductorRescate->id,
            'cedula' => $conductorRescate->cedula,
            'nombres' => $conductorRescate->nombre_completo,
            'cargo' => $conductorRescate->cargo,
            'rescate' => true,
        ]);

        $itemPendiente = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'DEF456',
            'doc_tras' => 'DT-DEF456',
            'colaborador_id' => $conductorRuta->id,
            'cedula' => $conductorRuta->cedula,
            'nombres' => $conductorRuta->nombre_completo,
        ]);
        $this->vehiculoId($itemPendiente->placa);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $itemAsignado->id,
            'vehiculo_id' => $this->vehiculoId($itemAsignado->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorRuta->id,
        ]);
        $asignacionOriginal = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRuta->id,
            'tipo' => 'original',
            'asignado_en' => now(),
            'reemplazado_en' => now(),
        ]);
        $asignacionOriginal->evaluacion()->create(['estado' => 'no_aplica']);
        $asignacionRescate = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorRescate->id,
            'tipo' => 'rescate',
            'asignado_en' => now(),
        ]);
        $asignacionRescate->evaluacion()->create(['estado' => 'pendiente']);

        $servicio = app(InspeccionService5s::class);

        $this->assertContains(
            $itemPendiente->id,
            $servicio->idsItemsPendientesDelRescate($conductorRescate, $modulacion->fecha, 'UC')
        );
        $this->assertTrue(
            $servicio->puedeAccederComoRescate(
                $conductorRescate,
                $itemPendiente->id,
                $modulacion->fecha
            )
        );
    }

    public function test_flota_cannot_assign_a_rescue_driver_from_the_inspection_form(): void
    {
        Storage::fake('public');
        $flota = $this->crearUsuarioConRol('Flota');
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescate = $this->crearConductor('Rescate');
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('flota/inspecciones-5s/create')
                ->missing('conductor_rescate_id')
                ->missing('conductores_rescate'));

        $this->actingAs($flota)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'kilometraje_actual' => 100000,
                'conductor_rescate_id' => $conductorRescate->id,
                'firma_flota' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $conductorRuta->id,
            'tipo' => 'original',
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $conductorRescate->id,
        ]);
    }

    public function test_history_preserves_each_driver_score_and_status(): void
    {
        $flota = $this->crearUsuarioConRol('Flota');
        $conductorA = $this->crearConductor('Conductor A');
        $conductorB = $this->crearConductor('Conductor B');
        $conductorPendiente = $this->crearConductor('Conductor pendiente');
        [$modulacion, $item] = $this->crearPlaneacion($conductorA);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorA->id,
        ]);

        $asignacionA = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorA->id,
            'tipo' => 'original',
            'asignado_en' => now()->subHours(3),
            'reemplazado_en' => now()->subHours(2),
        ]);
        $asignacionB = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorB->id,
            'tipo' => 'rescate',
            'asignado_en' => now()->subHours(2),
            'reemplazado_en' => now()->subHour(),
        ]);
        $asignacionPendiente = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductorPendiente->id,
            'tipo' => 'rescate',
            'asignado_en' => now()->subHour(),
        ]);
        $inspeccion->tripulantes()->firstOrCreate(['colaborador_id' => $conductorB->id]);
        $inspeccion->tripulantes()->firstOrCreate(['colaborador_id' => $conductorPendiente->id]);

        foreach ([[$asignacionA, 9], [$asignacionB, 7]] as [$asignacion, $puntaje]) {
            $evaluacion = $asignacion->evaluacion()->create([
                'estado' => 'realizada',
                'fecha_realizacion' => now(),
            ]);

            foreach (VehiculoInspeccion5sCriterio::query()->orderBy('orden')->get() as $criterio) {
                $evaluacion->respuestas()->create([
                    'inspeccion_id' => $inspeccion->id,
                    'criterio_id' => $criterio->id,
                    'resultado' => $criterio->orden <= $puntaje,
                ]);
            }

            $evaluacion->evidencias()->create([
                'inspeccion_id' => $inspeccion->id,
                'archivo_path' => "inspecciones/{$asignacion->id}.jpg",
                'nombre_original' => 'evidencia.jpg',
            ]);
        }

        $asignacionPendiente->evaluacion()->create(['estado' => 'pendiente']);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumen.realizadas', 2)
                ->where('resumen.faltantes', 1)
                ->where('inspecciones.total', 3)
                ->has('inspecciones.data', 3)
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorA->nombre_completo)
                ->where('inspecciones.data.0.conductores.0.asignacion_id', $asignacionA->id)
                ->where('inspecciones.data.0.conductores.0.tiene_evaluacion', true)
                ->where('inspecciones.data.0.conductores.0.diligenciada_por', $conductorA->nombre_completo)
                ->where('inspecciones.data.0.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.0.conductores.0.puntaje', 9)
                ->where('inspecciones.data.0.conductores.0.porcentaje', 82)
                ->where('inspecciones.data.1.conductores.0.nombre', $conductorB->nombre_completo)
                ->where('inspecciones.data.1.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.1.conductores.0.puntaje', 7)
                ->where('inspecciones.data.2.conductores.0.nombre', $conductorPendiente->nombre_completo)
                ->where('inspecciones.data.2.conductores.0.estado', 'pendiente'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'estado' => 'realizadas',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 2)
                ->has('inspecciones.data.0.conductores', 1)
                ->has('inspecciones.data.1.conductores', 1)
                ->where('inspecciones.data.0.conductores.0.estado', 'realizada')
                ->where('inspecciones.data.1.conductores.0.estado', 'realizada'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'estado' => 'pendientes',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 1)
                ->has('inspecciones.data.0.conductores', 1)
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorPendiente->nombre_completo));

        $this->actingAs($flota)
            ->delete(route('flota.inspecciones-5s.asignaciones.destroy', [
                $inspeccion->id,
                $asignacionB->id,
            ]))
            ->assertRedirect();

        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_asignaciones', [
            'id' => $asignacionB->id,
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_evaluaciones', [
            'asignacion_id' => $asignacionB->id,
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_asignaciones', [
            'id' => $asignacionA->id,
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_asignaciones', [
            'id' => $asignacionPendiente->id,
        ]);
        $this->assertModelExists($inspeccion);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'colaborador' => $conductorB->cedula,
                'estado' => 'todos',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 0));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'colaborador' => $conductorPendiente->nombre_completo,
                'estado' => 'pendientes',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('inspecciones.data', 1)
                ->has('inspecciones.data.0.conductores', 1)
                ->where('inspecciones.data.0.conductores.0.nombre', $conductorPendiente->nombre_completo)
                ->where('inspecciones.data.0.conductores.0.estado', 'pendiente'));

        $usuarioA = $this->crearUsuarioConRol('Reparto');
        $usuarioA->colaborador()->save($conductorA);
        $usuarioB = $this->crearUsuarioConRol('Reparto');
        $usuarioB->colaborador()->save($conductorB);

        $this->actingAs($usuarioA)
            ->get(route('flota.inspecciones-5s.index', ['fecha' => $modulacion->fecha]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos_asignados.0.inspeccion_asignacion_id', $asignacionA->id));

        $this->actingAs($usuarioA)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [$inspeccion->id, $asignacionA->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('asignacion_id', $asignacionA->id)
                ->where('responsable_nombre', $conductorA->nombre_completo));

        $this->actingAs($usuarioA)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [$inspeccion->id, $asignacionB->id]))
            ->assertNotFound();

        $this->actingAs($usuarioB)
            ->get(route('flota.inspecciones-5s.asignaciones.edit', [$inspeccion->id, $asignacionB->id]))
            ->assertNotFound();

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.asignaciones.show', [$inspeccion->id, $asignacionB->id]))
            ->assertNotFound();

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.asignaciones.update', [$inspeccion->id, $asignacionA->id]), [
                'criterios' => [
                    's1_c1' => ['resultado' => false, 'accion_correctiva' => 'Corrección exclusiva A'],
                ],
            ])
            ->assertRedirect(route('flota.inspecciones-5s.asignaciones.show', [$inspeccion->id, $asignacionA->id]));

        $criterioInicial = VehiculoInspeccion5sCriterio::query()->where('orden', 1)->value('id');
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'evaluacion_id' => $asignacionA->evaluacion->id,
            'criterio_id' => $criterioInicial,
            'resultado' => false,
            'accion_correctiva' => 'Corrección exclusiva A',
        ]);
        $this->assertDatabaseMissing('vehiculo_inspeccion_5s_respuestas', [
            'inspeccion_id' => $inspeccion->id,
            'criterio_id' => $criterioInicial,
            'resultado' => true,
        ]);
    }

    public function test_editing_mileage_updates_the_active_evaluation_and_reloads_the_new_value(): void
    {
        $flota = $this->crearUsuarioConRol('Flota');
        $conductor = $this->crearConductor('Ruta');
        [$modulacion, $item] = $this->crearPlaneacion($conductor);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductor->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductor->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ]);
        $evaluacion = $asignacion->evaluacion()->create([
            'estado' => 'pendiente',
            'kilometraje_actual' => 7472420,
        ]);

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'kilometraje_actual' => 7472421,
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $this->assertNull($inspeccion->fresh()->kilometraje_actual);
        $this->assertSame(7472421, $evaluacion->fresh()->kilometraje_actual);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kilometraje_actual', 7472421));
    }

    private function crearUsuarioConRol(string $rol): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($rol, 'web'));

        return $user;
    }

    private function crearConductor(string $nombre, string $cargo = 'Conductor', bool $activo = true): Colaborador
    {
        return Colaborador::create([
            'cedula' => (string) random_int(1000000000, 1999999999),
            'nombres' => $nombre,
            'apellidos' => 'Prueba',
            'cargo' => $cargo,
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => $activo,
        ]);
    }

    private function crearPlaneacion(Colaborador $conductor): array
    {
        $modulacion = Modulacion::create([
            'fecha' => now('America/Bogota')->toDateString(),
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ABC123',
            'doc_tras' => 'DT-ABC123',
            'colaborador_id' => $conductor->id,
            'cedula' => $conductor->cedula,
            'nombres' => $conductor->nombre_completo,
        ]);
        $this->vehiculoId($item->placa);

        return [$modulacion, $item];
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
        return collect(VehiculoInspeccion5s::criterioKeys())
            ->mapWithKeys(fn (string $criterio) => [
                $criterio => ['resultado' => true, 'accion_correctiva' => ''],
            ])
            ->all();
    }
}
