<?php

namespace Tests\Feature\Reparto;

use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\ModulacionNovedad;
use App\Models\GeovictoriaAsistencia;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ModulacionDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Reparto', 'web');
        Role::findOrCreate('Administrador', 'web');
    }

    private function usuarioReparto(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Reparto');

        return $user;
    }

    private function usuarioAdministrador(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Administrador');

        return $user;
    }

    public function test_administrador_guarda_novedad_rescate_en_batch(): void
    {
        foreach (['UC', 'UD'] as $centro) {
            $cedula = $centro === 'UC' ? '900000099' : '900000098';
            $placa = $centro === 'UC' ? 'RES123' : 'RES456';

            $this->actingAs($this->usuarioAdministrador())
                ->postJson(route('reparto.modulacion.storeBatchApi'), [
                    'fecha' => '2026-12-28',
                    'centro' => $centro,
                    'rutas' => [[
                        'placa' => $placa,
                        'tripulacion' => [],
                        'viajes' => [],
                    ]],
                    'novedades' => [[
                        'cedula' => $cedula,
                        'nombres' => 'Conductor Rescate',
                        'cargo' => 'CONDUCTOR',
                        'fijo' => false,
                        'rescate' => true,
                        'permiso' => false,
                        'no_asitio' => false,
                        'incapacidad' => false,
                        'vacaciones' => false,
                    ]],
                ])
                ->assertOk();

            $this->assertDatabaseHas('modulacion_novedades', [
                'cedula' => $cedula,
                'rescate' => true,
            ]);
        }
    }

    public function test_administrador_actualiza_rescate_en_planeacion_uc_existente(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC999',
            'tripulacion' => [],
            'viajes' => [],
        ]);
        $novedad = ModulacionNovedad::create([
            'modulacion_id' => $modulacion->id,
            'cedula' => '900000077',
            'nombres' => 'Rescate UC',
            'cargo' => 'CONDUCTOR',
            'fijo' => false,
            'rescate' => false,
        ]);

        $this->actingAs($this->usuarioAdministrador())
            ->postJson(route('reparto.modulacion.storeBatchApi'), [
                'modulacion_id' => $modulacion->id,
                'fecha' => '2026-12-28',
                'centro' => 'UC',
                'rutas' => [[
                    'id' => ModulacionItem::where('modulacion_id', $modulacion->id)->value('id'),
                    'placa' => 'UC999',
                    'tripulacion' => [],
                    'viajes' => [],
                ]],
                'novedades' => [[
                    'id' => $novedad->id,
                    'modulacion_id' => $modulacion->id,
                    'cedula' => '900000077',
                    'nombres' => 'Rescate UC',
                    'cargo' => 'CONDUCTOR',
                    'fijo' => false,
                    'rescate' => true,
                    'permiso' => false,
                    'no_asitio' => false,
                    'incapacidad' => false,
                    'vacaciones' => false,
                    'orden' => 0,
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('modulacion_novedades', [
            'id' => $novedad->id,
            'rescate' => true,
        ]);
    }

    public function test_administrador_actualiza_rescate_individualmente_en_uc_y_ud(): void
    {
        foreach (['UC', 'UD'] as $centro) {
            $modulacion = Modulacion::create([
                'fecha' => '2026-12-28',
                'centro' => $centro,
            ]);
            $novedad = ModulacionNovedad::create([
                'modulacion_id' => $modulacion->id,
                'cedula' => $centro === 'UC' ? '900000066' : '900000065',
                'nombres' => "Rescate {$centro}",
                'cargo' => 'CONDUCTOR',
                'rescate' => false,
            ]);

            $this->actingAs($this->usuarioAdministrador())
                ->put(route('reparto.modulacion.updateNovedad', $novedad->id), [
                    'rescate' => true,
                ])
                ->assertRedirect();

            $this->assertDatabaseHas('modulacion_novedades', [
                'id' => $novedad->id,
                'rescate' => true,
            ]);
        }
    }

    public function test_guardar_planeacion_uc_con_inspeccion_5s_conserva_la_ruta_existente(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC510',
            'tripulacion' => [],
            'viajes' => [],
        ]);
        $vehiculo = Vehiculo::create([
            'placa' => 'UC510',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
        ]);

        $this->actingAs($this->usuarioAdministrador())
            ->post(route('reparto.modulacion.storeBatch'), [
                'modulacion_id' => $modulacion->id,
                'modo' => 'editar',
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'rutas' => [[
                    'id' => $item->id,
                    'placa' => 'UC510',
                    'tripulacion' => [],
                    'viajes' => [],
                ]],
                'novedades' => [],
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'readOnly' => 'true',
            ]));

        $this->assertDatabaseHas('modulacion_items', [
            'id' => $item->id,
            'modulacion_id' => $modulacion->id,
        ]);
        $this->assertDatabaseHas('vehiculo_inspecciones_5s', [
            'id' => $inspeccion->id,
            'modulacion_item_id' => $item->id,
        ]);
    }

    public function test_guardar_planeacion_actualiza_el_vehiculo_de_una_inspeccion_5s_si_cambia_la_placa(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        $vehiculoAnterior = Vehiculo::create([
            'placa' => 'UC520',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $vehiculoNuevo = Vehiculo::create([
            'placa' => 'UC521',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => $vehiculoAnterior->placa,
            'tripulacion' => [],
            'viajes' => [],
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculoAnterior->id,
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
        ]);

        $this->actingAs($this->usuarioAdministrador())
            ->post(route('reparto.modulacion.storeBatch'), [
                'modulacion_id' => $modulacion->id,
                'modo' => 'editar',
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'rutas' => [[
                    'id' => $item->id,
                    'placa' => $vehiculoNuevo->placa,
                    'tripulacion' => [],
                    'viajes' => [],
                ]],
                'novedades' => [],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('modulacion_items', [
            'id' => $item->id,
            'placa' => $vehiculoNuevo->placa,
        ]);
        $this->assertDatabaseHas('vehiculo_inspecciones_5s', [
            'id' => $inspeccion->id,
            'vehiculo_id' => $vehiculoNuevo->id,
            'centro' => 'UC',
        ]);
    }

    public function test_guardar_planeacion_no_elimina_una_ruta_uc_con_inspeccion_5s(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC511',
            'tripulacion' => [],
            'viajes' => [],
        ]);
        $vehiculo = Vehiculo::create([
            'placa' => 'UC511',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
        ]);

        $this->actingAs($this->usuarioAdministrador())
            ->post(route('reparto.modulacion.storeBatch'), [
                'modulacion_id' => $modulacion->id,
                'modo' => 'editar',
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'rutas' => [[
                    'placa' => 'UC512',
                    'tripulacion' => [],
                    'viajes' => [],
                ]],
                'novedades' => [],
            ])
            ->assertSessionHasErrors('rutas');

        $this->assertDatabaseHas('modulacion_items', ['id' => $item->id]);
        $this->assertDatabaseHas('vehiculo_inspecciones_5s', [
            'id' => $inspeccion->id,
            'modulacion_item_id' => $item->id,
        ]);
    }

    public function test_guardar_planeacion_uc_conserva_ruta_5s_si_el_payload_no_incluye_id(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC513',
            'tripulacion' => [],
            'viajes' => [],
        ]);
        $vehiculo = Vehiculo::create([
            'placa' => 'UC513',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
        ]);

        $this->actingAs($this->usuarioAdministrador())
            ->post(route('reparto.modulacion.storeBatch'), [
                'modulacion_id' => $modulacion->id,
                'modo' => 'editar',
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'rutas' => [[
                    'placa' => 'UC513',
                    'tripulacion' => [],
                    'viajes' => [],
                ]],
                'novedades' => [],
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha' => $modulacion->fecha,
                'centro' => 'UC',
                'readOnly' => 'true',
            ]));

        $this->assertDatabaseHas('modulacion_items', [
            'id' => $item->id,
            'placa' => 'UC513',
        ]);
        $this->assertDatabaseHas('vehiculo_inspecciones_5s', [
            'id' => $inspeccion->id,
            'modulacion_item_id' => $item->id,
        ]);
    }

    public function test_otro_perfil_no_puede_actualizar_rescate_individualmente(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-28',
            'centro' => 'UC',
        ]);
        $novedad = ModulacionNovedad::create([
            'modulacion_id' => $modulacion->id,
            'cedula' => '900000064',
            'nombres' => 'Rescate protegido',
            'cargo' => 'CONDUCTOR',
            'rescate' => false,
        ]);

        $this->actingAs($this->usuarioReparto())
            ->put(route('reparto.modulacion.updateNovedad', $novedad->id), [
                'rescate' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('modulacion_novedades', [
            'id' => $novedad->id,
            'rescate' => false,
        ]);
    }

    private function crearPlaneacion(): Modulacion
    {
        return Modulacion::create([
            'fecha'             => '2026-09-29',
            'centro'            => 'UC',
            'ud_programado_por' => 'Usuario de prueba',
        ]);
    }

    private function crearRuta(Modulacion $modulacion, string $placa): ModulacionItem
    {
        return ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => $placa,
            'tripulacion' => [],
            'viajes' => [],
        ]);
    }

    public function test_guardar_planeacion_redirige_a_sus_detalles_en_modo_lectura(): void
    {
        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha'   => '2026-09-29',
                'centro'  => 'UC',
                'rutas'   => [
                    [
                        'placa'       => 'AAA111',
                        'tripulacion' => [],
                        'viajes'      => [],
                    ],
                ],
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha'    => '2026-09-29',
                'centro'   => 'UC',
                'readOnly' => 'true',
            ]));

        $modulacion = Modulacion::query()->where('fecha', '2026-09-29')->where('centro', 'UC')->firstOrFail();
        $this->assertDatabaseHas('modulacion_items', [
            'modulacion_id' => $modulacion->id,
            'placa'         => 'AAA111',
        ]);
    }

    public function test_guardado_persiste_el_orden_alfabetico_de_novedades(): void
    {
        $response = $this->actingAs($this->usuarioReparto())
            ->postJson(route('reparto.modulacion.storeBatchApi'), [
                'fecha'  => '2026-12-01',
                'centro' => 'UC',
                'rutas'  => [[
                    'placa'       => 'ORD123',
                    'tripulacion' => [],
                    'viajes'      => [],
                ]],
                'novedades' => [
                    [
                        'cedula'        => '900000002',
                        'nombres'       => 'Zorro',
                        'observaciones' => 'Zorro en permiso',
                        'orden'         => 1,
                    ],
                    [
                        'cedula'        => '900000001',
                        'nombres'       => 'Arbol',
                        'observaciones' => 'Árbol en permiso',
                        'orden'         => 0,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('modulacion.novedades.0.observaciones', 'Árbol en permiso')
            ->assertJsonPath('modulacion.novedades.1.observaciones', 'Zorro en permiso');

        $modulacionId = $response->json('modulacion_id');
        $this->assertDatabaseHas('modulacion_novedades', [
            'modulacion_id' => $modulacionId,
            'cedula' => '900000001',
            'orden' => 0,
        ]);
        $this->assertDatabaseHas('modulacion_novedades', [
            'modulacion_id' => $modulacionId,
            'cedula' => '900000002',
            'orden' => 1,
        ]);
    }

    public function test_creacion_inicia_manana_segun_la_zona_horaria_de_bogota(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 04:00:00', 'UTC'));

        try {
            $this->actingAs($this->usuarioReparto())
                ->get(route('reparto.modulacion.index', ['modo' => 'crear']))
                ->assertInertia(fn ($page) => $page
                    ->component('reparto/modulacion/index')
                    ->where('fecha', '2026-12-01'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_dejar_de_ser_fijo_no_se_propaga_y_conserva_colaborador_e_historial(): void
    {
        $colaborador = Colaborador::create([
            'cedula'          => '900777888',
            'nombres'         => 'Laura',
            'apellidos'       => 'Prueba',
            'cargo'           => 'Operaria',
            'area'            => 'Operativa',
            'centro'          => 'UC',
            'estado_registro' => 'completo',
            'is_active'       => true,
        ]);
        $planeacionAnterior = Modulacion::create(['fecha' => '2026-09-28', 'centro' => 'UC']);
        $fijoAnterior = ModulacionNovedad::create([
            'modulacion_id'  => $planeacionAnterior->id,
            'colaborador_id' => $colaborador->id,
            'cedula'         => $colaborador->cedula,
            'nombres'        => 'Laura Prueba',
            'cargo'          => 'Operaria',
            'fijo'           => true,
        ]);
        $planeacionActual = Modulacion::create(['fecha' => '2026-09-29', 'centro' => 'UC']);
        $fijoDesactivado = ModulacionNovedad::create([
            'modulacion_id'  => $planeacionActual->id,
            'colaborador_id' => $colaborador->id,
            'cedula'         => $colaborador->cedula,
            'nombres'        => 'Laura Prueba',
            'cargo'          => 'Operaria',
            'fijo'           => false,
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.index', ['fecha' => '2026-09-30', 'centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/index')
                ->where('fijosIniciales', []));

        $this->assertModelExists($colaborador);
        $this->assertDatabaseHas('modulacion_novedades', ['id' => $fijoAnterior->id, 'fijo' => true]);
        $this->assertDatabaseHas('modulacion_novedades', ['id' => $fijoDesactivado->id, 'fijo' => false]);
        $this->assertFalse(Schema::hasColumn('modulacion_novedades', 'fijo_rescate'));
        $this->assertFalse(Schema::hasColumn('modulacion_novedades', 'fijo_taller'));
    }

    public function test_cobertura_clasifica_los_colaboradores_unicamente_como_personal_fijo(): void
    {
        $colaborador = Colaborador::create([
            'cedula'          => '900888777',
            'nombres'         => 'Andrés',
            'apellidos'       => 'Prueba',
            'cargo'           => 'Operario',
            'area'            => 'Operativa',
            'centro'          => 'UC',
            'estado_registro' => 'completo',
            'is_active'       => true,
        ]);
        $planeacion = Modulacion::create(['fecha' => '2026-09-29', 'centro' => 'UC']);
        ModulacionNovedad::create([
            'modulacion_id'  => $planeacion->id,
            'colaborador_id' => $colaborador->id,
            'cedula'         => $colaborador->cedula,
            'nombres'        => 'Andrés Prueba',
            'cargo'          => 'Operario',
            'fijo'           => true,
        ]);

        $cobertura = app(\App\Services\Seguridad\CoberturaPlaneacionService::class);

        $this->assertSame(
            'Personal Fijo',
            $cobertura->resolverPlaneacionRuta($colaborador, '2026-09-29')['ruta_asignada'],
        );
        $this->assertSame(
            'Personal Fijo',
            $cobertura->obtenerResumenCobertura('2026-09-29', '2026-09-29')['todos_planeados'][0]['ruta_asignada'],
        );
    }

    public function test_editar_fecha_traslada_la_planeacion_existente_sin_crear_copia(): void
    {
        $origen = Modulacion::create([
            'fecha' => '2026-09-29',
            'centro' => 'UC',
            'ud_programado_por' => 'Usuario origen',
        ]);
        $rutaOrigen = ModulacionItem::create([
            'modulacion_id' => $origen->id,
            'placa' => 'AAA111',
            'tripulacion' => [],
            'viajes' => [],
        ]);

        $destino = Modulacion::create([
            'fecha' => '2026-09-30',
            'centro' => 'UC',
            'ud_programado_por' => 'Usuario destino',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $destino->id,
            'placa' => 'BBB222',
            'tripulacion' => [],
            'viajes' => [],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha' => '2026-09-30',
                'centro' => 'UC',
                'modo' => 'editar',
                'traslado_conflicto' => 'reemplazar',
                'modulacion_id' => $origen->id,
                'rutas' => [
                    [
                        'placa' => 'AAA111',
                        'tripulacion' => [],
                        'viajes' => [],
                    ],
                ],
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha' => '2026-09-30',
                'centro' => 'UC',
                'readOnly' => 'true',
            ]));

        $this->assertDatabaseHas('modulaciones', [
            'id' => $origen->id,
            'fecha' => '2026-09-30',
            'centro' => 'UC',
        ]);
        $this->assertDatabaseMissing('modulaciones', ['id' => $destino->id]);
        $this->assertDatabaseHas('modulacion_items', [
            'id' => $rutaOrigen->id,
            'modulacion_id' => $origen->id,
            'placa' => 'AAA111',
        ]);
        $this->assertDatabaseMissing('modulaciones', [
            'fecha' => '2026-09-29',
            'centro' => 'UC',
        ]);
        $this->assertDatabaseCount('modulacion_items', 1);
        $this->assertDatabaseMissing('modulacion_items', [
            'placa' => 'BBB222',
        ]);
    }

    public function test_edicion_con_conflicto_de_fecha_requiere_elegir_estrategia(): void
    {
        $origen = $this->crearPlaneacion();
        $this->crearRuta($origen, 'AAA111');

        $destino = Modulacion::create([
            'fecha' => '2026-09-30',
            'centro' => 'UC',
            'ud_programado_por' => 'Usuario destino',
        ]);
        $rutaDestino = $this->crearRuta($destino, 'BBB222');

        $this->actingAs($this->usuarioReparto())
            ->from(route('reparto.modulacion.index', ['fecha' => $origen->fecha, 'centro' => 'UC']))
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha' => '2026-09-30',
                'centro' => 'UC',
                'modo' => 'editar',
                'modulacion_id' => $origen->id,
                'rutas' => [
                    ['placa' => 'AAA111', 'tripulacion' => [], 'viajes' => []],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('rutas');

        $this->assertDatabaseHas('modulaciones', ['id' => $origen->id, 'fecha' => '2026-09-29']);
        $this->assertDatabaseHas('modulaciones', ['id' => $destino->id, 'fecha' => '2026-09-30']);
        $this->assertDatabaseHas('modulacion_items', ['id' => $rutaDestino->id, 'placa' => 'BBB222']);
    }

    public function test_modo_creacion_no_puede_trasladar_una_planeacion_existente(): void
    {
        $origen = $this->crearPlaneacion();
        $this->crearRuta($origen, 'AAA111');

        $this->actingAs($this->usuarioReparto())
            ->from(route('reparto.modulacion.index', ['fecha' => $origen->fecha, 'centro' => 'UC']))
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha' => '2026-09-30',
                'centro' => 'UC',
                'modo' => 'crear',
                'modulacion_id' => $origen->id,
                'rutas' => [
                    ['placa' => 'AAA111', 'tripulacion' => [], 'viajes' => []],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('rutas');

        $this->assertDatabaseHas('modulaciones', ['id' => $origen->id, 'fecha' => '2026-09-29']);
        $this->assertDatabaseMissing('modulaciones', ['fecha' => '2026-09-30', 'centro' => 'UC']);
    }

    public function test_novedad_sin_colaborador_ni_cedula_no_se_guarda(): void
    {
        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha' => '2026-10-01',
                'centro' => 'UC',
                'rutas' => [
                    [
                        'placa' => 'AAA111',
                        'tripulacion' => [],
                        'viajes' => [],
                    ],
                ],
                'novedades' => [
                    [
                        'nombres' => 'Novedad sin identidad',
                        'observaciones' => 'No debe fusionarse con otras novedades',
                        'fijo' => false,
                    ],
                ],
            ])
            ->assertRedirect();

        $this->assertDatabaseCount('modulacion_novedades', 0);
    }

    public function test_guardar_varios_municipios_en_un_viaje_sin_barrios(): void
    {
        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.modulacion.storeBatch'), [
                'fecha'  => '2026-09-29',
                'centro' => 'UC',
                'rutas'  => [
                    [
                        'placa'       => 'AAA111',
                        'tripulacion' => [],
                        'viajes'      => [
                            [
                                'lugares'  => 'Albán',
                                'barrio'   => null,
                                'destinos' => [
                                    ['lugares' => 'Albán',     'barrio' => null],
                                    ['lugares' => 'La Unión',  'barrio' => null],
                                ],
                                'cliente'  => '125',
                                'peso'     => '12.5',
                            ],
                        ],
                    ],
                ],
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha'    => '2026-09-29',
                'centro'   => 'UC',
                'readOnly' => 'true',
            ]));

        $modulacion = Modulacion::query()->where('fecha', '2026-09-29')->where('centro', 'UC')->firstOrFail();
        $ruta = $modulacion->items()->where('placa', 'AAA111')->firstOrFail();
        $viaje = $ruta->viajes[0];

        $this->assertCount(2, $viaje['destinos']);
        $this->assertSame('Albán',    $viaje['destinos'][0]['lugares']);
        $this->assertNull($viaje['destinos'][0]['barrio']);
        $this->assertSame('La Unión', $viaje['destinos'][1]['lugares']);
        $this->assertNull($viaje['destinos'][1]['barrio']);
        $this->assertSame('125',  $viaje['cliente']);
        $this->assertSame('12.5', $viaje['peso']);
    }

    public function test_detalles_de_planeacion_acepta_solicitud_de_exportacion_desde_historial(): void
    {
        $modulacion = $this->crearPlaneacion();

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.index', [
                'fecha' => $modulacion->fecha,
                'readOnly' => 'true',
                'exportExcel' => 'true',
            ]))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/index')
                ->where('readOnly', true)
                ->where('exportExcel', true));
    }

    public function test_historial_muestra_al_responsable_de_reparto_en_lugar_del_conductor(): void
    {
        $modulacion = $this->crearPlaneacion();
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ABC123',
            'nombres' => 'Carlos Conductor',
            'cargo' => 'CONDUCTOR',
            'tripulacion' => [
                ['nombres' => 'Carlos Conductor', 'cargo' => 'CONDUCTOR'],
                ['nombres' => 'Ana Responsable', 'cargo' => 'RESPONSABLE DE REPARTO'],
            ],
            'viajes' => [],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.historial'))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/historial')
                ->where('planeaciones.data.0.rutas_detalle.0.responsable', 'Ana Responsable'));
    }

    public function test_historial_entrega_el_cargo_de_los_tripulantes_para_resaltar_la_ruta(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'COL123');
        $ruta->update([
            'tripulacion' => [
                ['nombres' => 'Carlos Conductor', 'cedula' => '900000001', 'cargo' => 'CONDUCTOR'],
                ['nombres' => 'Ana Responsable', 'cedula' => '900000002', 'cargo' => 'RESPONSABLE DE REPARTO'],
                ['nombres' => 'Luis Auxiliar', 'cedula' => '900000003', 'cargo' => 'AUXILIAR DE REPARTO'],
            ],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.historial', [
                'centro' => 'UC',
                'search' => '900000003',
            ]))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/historial')
                ->where('planeaciones.data.0.rutas_detalle.0.responsable', 'Ana Responsable')
                ->where('planeaciones.data.0.rutas_detalle.0.responsable_cargo', 'RESPONSABLE DE REPARTO')
                ->where('planeaciones.data.0.rutas_detalle.0.tripulantes.0.cargo', 'CONDUCTOR')
                ->where('planeaciones.data.0.rutas_detalle.0.tripulantes.1.cargo', 'RESPONSABLE DE REPARTO')
                ->where('planeaciones.data.0.rutas_detalle.0.tripulantes.2.cargo', 'AUXILIAR DE REPARTO'));
    }

    public function test_tripulacion_recibe_colaboradores_con_su_area_incluyendo_responsable_de_reparto(): void
    {
        Colaborador::create([
            'cedula'           => '900111111',
            'nombres'          => 'Ana',
            'apellidos'        => 'Operativa',
            'cargo'            => 'RESPONSABLE DE REPARTO',
            'area'             => 'Operativa',
            'centro'           => 'UC',
            'estado_registro'  => 'completo',
            'is_active'        => true,
        ]);

        Colaborador::create([
            'cedula'           => '900222222',
            'nombres'          => 'Beto',
            'apellidos'        => 'Administrativo',
            'cargo'            => 'AUXILIAR ADMINISTRATIVO',
            'area'             => 'Administrativa',
            'centro'           => 'UC',
            'estado_registro'  => 'completo',
            'is_active'        => true,
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.index', ['fecha' => '2026-09-29', 'centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/index')
                ->has('colaboradores', 2)
                ->where('colaboradores.0.cargo', 'RESPONSABLE DE REPARTO')
                ->where('colaboradores.0.area', 'OPERATIVA'));
    }

    public function test_modulacion_carga_y_sincroniza_el_catalogo_de_cargos_de_geovictoria(): void
    {
        GeovictoriaAsistencia::create([
            'identificador' => '900333333',
            'fecha' => '2026-11-13',
            'nombres' => 'Carla',
            'cargo' => 'CARGO NUEVO DE GEOVICTORIA',
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.index', ['fecha' => '2026-11-13']))
            ->assertInertia(fn ($page) => $page
                ->component('reparto/modulacion/index')
                ->where('cargosCatalogo', ['CARGO NUEVO DE GEOVICTORIA']));

        $this->assertDatabaseHas('cargos', ['nombre' => 'CARGO NUEVO DE GEOVICTORIA']);
    }

    public function test_check_fecha_refresca_el_catalogo_de_cargos_de_geovictoria(): void
    {
        GeovictoriaAsistencia::create([
            'identificador' => '900444444',
            'fecha'         => '2026-11-13',
            'nombres'       => 'Diego',
            'cargo'         => 'CARGO ACTUALIZADO',
        ]);
        Colaborador::create([
            'cedula'          => '900555555',
            'nombres'         => 'Elena',
            'apellidos'       => 'Actualizada',
            'cargo'           => 'CARGO VIGENTE',
            'area'            => 'Operativa',
            'centro'          => 'UC',
            'estado_registro' => 'completo',
            'is_active'       => true,
        ]);

        $this->actingAs($this->usuarioReparto())
            ->getJson(route('reparto.modulacion.checkFecha', ['fecha' => '2026-11-14', 'centro' => 'UC']))
            ->assertOk()
            ->assertJsonPath('cargosCatalogo.0', 'CARGO ACTUALIZADO')
            ->assertJsonPath('colaboradores.0.cargo', 'CARGO VIGENTE');

        $this->assertDatabaseHas('cargos', ['nombre' => 'CARGO ACTUALIZADO']);
    }

    public function test_check_fecha_solo_existencia_precarga_la_planeacion_sin_refrescar_catalogos(): void
    {
        GeovictoriaAsistencia::create([
            'identificador' => '900444444',
            'fecha'         => '2026-11-13',
            'nombres'       => 'Diego',
            'cargo'         => 'CARGO NO DEBE ACTUALIZARSE',
        ]);
        $modulacion = $this->crearPlaneacion();
        $this->crearRuta($modulacion, 'AAA111');

        $this->actingAs($this->usuarioReparto())
            ->getJson(route('reparto.modulacion.checkFecha', [
                'fecha'          => '2026-09-29',
                'centro'         => 'UC',
                'solo_existencia' => true,
            ]))
            ->assertOk()
            ->assertJsonPath('exists', true)
            ->assertJsonPath('modulacion.items.0.placa', 'AAA111')
            ->assertJsonMissingPath('cargosCatalogo')
            ->assertJsonMissingPath('colaboradores')
            ->assertJsonMissingPath('fijosIniciales');

        $this->assertDatabaseMissing('cargos', ['nombre' => 'CARGO NO DEBE ACTUALIZARSE']);
    }

    public function test_nueva_programacion_guarda_el_cargo_vigente_del_colaborador(): void
    {
        $colaborador = Colaborador::create([
            'cedula'          => '900666666',
            'nombres'         => 'Fabio',
            'apellidos'       => 'Actual',
            'cargo'           => 'CARGO VIGENTE',
            'area'            => 'Operativa',
            'centro'          => 'UC',
            'estado_registro' => 'completo',
            'is_active'       => true,
        ]);

        $this->actingAs($this->usuarioReparto())
            ->postJson(route('reparto.modulacion.storeBatchApi'), [
                'fecha'  => '2026-11-15',
                'centro' => 'UC',
                'rutas'  => [[
                    'placa'       => 'DDD444',
                    'tripulacion' => [[
                        'colaborador_id' => $colaborador->id,
                        'cedula'         => $colaborador->cedula,
                        'nombres'        => $colaborador->nombre_completo,
                        'cargo'          => 'CARGO ANTERIOR',
                    ]],
                    'viajes' => [],
                ]],
            ])
            ->assertOk();

        $this->assertSame(
            'CARGO VIGENTE',
            Modulacion::query()->whereDate('fecha', '2026-11-15')->where('centro', 'UC')->firstOrFail()->items()->firstOrFail()->tripulacion[0]['cargo'],
        );
    }

    public function test_editar_programacion_conserva_el_cargo_historico_guardado(): void
    {
        $colaborador = Colaborador::create([
            'cedula'          => '900777777',
            'nombres'         => 'Gloria',
            'apellidos'       => 'Actualizada',
            'cargo'           => 'CARGO ACTUAL',
            'area'            => 'Operativa',
            'centro'          => 'UC',
            'estado_registro' => 'completo',
            'is_active'       => true,
        ]);
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'EEE555');
        $ruta->update([
            'tripulacion' => [[
                'colaborador_id' => $colaborador->id,
                'cedula'         => $colaborador->cedula,
                'nombres'        => $colaborador->nombre_completo,
                'cargo'          => 'CARGO HISTORICO',
            ]],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->postJson(route('reparto.modulacion.storeBatchApi'), [
                'modulacion_id' => $modulacion->id,
                'fecha'         => $modulacion->fecha,
                'centro'        => $modulacion->centro,
                'rutas'         => [[
                    'placa'       => $ruta->placa,
                    'tripulacion' => [[
                        'colaborador_id' => $colaborador->id,
                        'cedula'         => $colaborador->cedula,
                        'nombres'        => $colaborador->nombre_completo,
                        'cargo'          => $colaborador->cargo,
                    ]],
                    'viajes' => [],
                ]],
            ])
            ->assertOk();

        $this->assertSame(
            'CARGO HISTORICO',
            $modulacion->fresh()->items()->firstOrFail()->tripulacion[0]['cargo'],
        );
    }

    public function test_historial_deja_vacio_el_responsable_si_no_hay_responsable_de_reparto(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'CCC333');
        $ruta->update([
            'tripulacion' => [
                ['nombres' => 'Responsable de ruta', 'cargo' => 'RESPONSABLE DE RUTA'],
                ['nombres' => 'Carlos Conductor', 'cargo' => 'CONDUCTOR'],
            ],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.modulacion.historial'))
            ->assertInertia(fn ($page) => $page
                ->where('planeaciones.data.0.rutas_detalle.0.responsable', ''));
    }

    public function test_eliminar_una_ruta_con_otras_rutas_conserva_la_planeacion(): void
    {
        $modulacion = $this->crearPlaneacion();
        $rutaEliminada = $this->crearRuta($modulacion, 'AAA111');
        $rutaConservada = $this->crearRuta($modulacion, 'BBB222');

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroyItem', $rutaEliminada->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('modulacion_items', ['id' => $rutaEliminada->id]);
        $this->assertDatabaseHas('modulacion_items', ['id' => $rutaConservada->id]);
        $this->assertDatabaseHas('modulaciones', ['id' => $modulacion->id]);
    }

    public function test_eliminar_un_viaje_de_tres_conserva_la_placa_tripulacion_y_otros_viajes(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'AAA111');
        $otraRuta = $this->crearRuta($modulacion, 'BBB222');
        $ruta->update([
            'viajes' => [
                ['lugares' => 'Albán', 'barrio' => 'Centro'],
                ['lugares' => 'Pasto', 'barrio' => 'Centro'],
                ['lugares' => 'Ipiales', 'barrio' => 'Centro'],
            ],
            'tripulacion' => [
                ['colaborador_id' => 101, 'cedula' => '123456', 'nombres' => 'Colaborador Ruta A'],
            ],
        ]);

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroyViaje', [
                'id' => $ruta->id,
                'viajeIndex' => 0,
            ]), [
                'return_fecha' => $modulacion->fecha,
                'return_read_only' => true,
            ])
            ->assertRedirect(route('reparto.modulacion.index', [
                'fecha'    => $modulacion->fecha,
                'centro'   => 'UC',
                'readOnly' => 'true',
            ]));

        $this->assertSame([
            ['lugares' => 'Pasto', 'barrio' => 'Centro'],
            ['lugares' => 'Ipiales', 'barrio' => 'Centro'],
        ], $ruta->fresh()->viajes);
        $this->assertSame('AAA111', $ruta->fresh()->placa);
        $this->assertSame('Colaborador Ruta A', $ruta->fresh()->tripulacion[0]['nombres']);
        $this->assertDatabaseHas('modulacion_items', ['id' => $ruta->id]);
        $this->assertDatabaseHas('modulacion_items', ['id' => $otraRuta->id]);
        $this->assertDatabaseHas('modulaciones', ['id' => $modulacion->id]);
    }

    public function test_eliminar_el_ultimo_viaje_elimina_solo_su_ruta_si_hay_otras(): void
    {
        $modulacion = $this->crearPlaneacion();
        $rutaSinViajes = $this->crearRuta($modulacion, 'AAA111');
        $rutaSinViajes->update([
            'viajes' => [['lugares' => 'Albán', 'barrio' => 'Centro']],
        ]);
        $otraRuta = $this->crearRuta($modulacion, 'BBB222');

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroyViaje', [
                'id' => $rutaSinViajes->id,
                'viajeIndex' => 0,
            ]))
            ->assertRedirect();

        $this->assertDatabaseMissing('modulacion_items', ['id' => $rutaSinViajes->id]);
        $this->assertDatabaseHas('modulacion_items', ['id' => $otraRuta->id]);
        $this->assertDatabaseHas('modulaciones', ['id' => $modulacion->id]);
    }

    public function test_eliminar_el_ultimo_viaje_de_la_ultima_ruta_elimina_la_planeacion(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'AAA111');
        $ruta->update([
            'viajes' => [['lugares' => 'Albán', 'barrio' => 'Centro']],
        ]);
        $novedad = ModulacionNovedad::create([
            'modulacion_id' => $modulacion->id,
            'nombres' => 'Novedad de prueba',
        ]);

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroyViaje', [
                'id' => $ruta->id,
                'viajeIndex' => 0,
            ]))
            ->assertRedirect();

        $this->assertDatabaseMissing('modulacion_items', ['id' => $ruta->id]);
        $this->assertDatabaseMissing('modulacion_novedades', ['id' => $novedad->id]);
        $this->assertDatabaseMissing('modulaciones', ['id' => $modulacion->id]);
    }

    public function test_eliminar_la_ultima_ruta_elimina_permanentemente_la_planeacion(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'AAA111');
        $novedad = ModulacionNovedad::create([
            'modulacion_id' => $modulacion->id,
            'nombres' => 'Novedad de prueba',
        ]);

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroyItem', $ruta->id))
            ->assertRedirect();

        $this->assertDatabaseMissing('modulacion_items', ['id' => $ruta->id]);
        $this->assertDatabaseMissing('modulacion_novedades', ['id' => $novedad->id]);
        $this->assertDatabaseMissing('modulaciones', ['id' => $modulacion->id]);

        $this->get(route('reparto.modulacion.index', [
            'fecha' => $modulacion->fecha,
            'readOnly' => 'true',
        ]))->assertInertia(fn ($page) => $page
            ->component('reparto/modulacion/index')
            ->where('modulacion', null));
    }

    public function test_eliminar_desde_historial_elimina_la_planeacion_y_sus_rutas(): void
    {
        $modulacion = $this->crearPlaneacion();
        $ruta = $this->crearRuta($modulacion, 'AAA111');

        $this->actingAs($this->usuarioReparto())
            ->delete(route('reparto.modulacion.destroy', $modulacion->id))
            ->assertRedirect(route('reparto.modulacion.historial'));

        $this->assertDatabaseMissing('modulacion_items', ['id' => $ruta->id]);
        $this->assertDatabaseMissing('modulaciones', ['id' => $modulacion->id]);

        $this->get(route('reparto.modulacion.index', [
            'fecha' => $modulacion->fecha,
            'readOnly' => 'true',
        ]))->assertInertia(fn ($page) => $page
            ->component('reparto/modulacion/index')
            ->where('modulacion', null));
    }
}
