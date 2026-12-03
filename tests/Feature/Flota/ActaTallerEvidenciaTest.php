<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\ActaTaller;
use App\Models\Flota\ActaTallerEvidencia;
use App\Models\Flota\Vehiculo;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActaTallerEvidenciaTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_deriva_el_titulo_de_novedad_desde_la_descripcion(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');
        $descripcion = 'Novedad: '.str_repeat('x', 220);

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'novedades' => [
                [
                    'titulo' => 'Título que no debe prevalecer',
                    'descripcion' => $descripcion,
                ],
            ],
        ])->assertRedirect();

        $novedad = ActaTaller::firstOrFail()->novedades()->firstOrFail();
        $this->assertSame(substr($descripcion, 0, 200), $novedad->titulo);
        $this->assertSame($descripcion, $novedad->descripcion);
    }

    private function actingAsFlota(): User
    {
        $role = Role::create(['name' => 'Flota', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function crearVehiculo(string $placa): Vehiculo
    {
        return Vehiculo::create([
            'placa' => $placa,
            'centro' => 'UD',
            'is_active' => true,
        ]);
    }

    public function test_store_guarda_varios_archivos_pdf_y_excel_adjuntos_a_una_novedad(): void
    {
        Storage::fake('public');
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');

        $response = $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'novedades' => [
                [
                    'titulo' => 'Freno delantero desgastado',
                    'categoria' => 'Preventiva',
                    'lugar_intervencion' => 'Taller Interno',
                    'sistemas_requieren_intervencion' => 'Sistema de frenos',
                    'observacion_solucion' => 'Se reemplazaron las pastillas.',
                    'estado' => 'en_revision',
                    'realizada' => '1',
                    'sustitucion_componentes' => '1',
                    'sustitucion_componentes_detalle' => 'Pastillas de freno delanteras',
                    'ajustes_calibraciones' => '0',
                    'prueba_funcionamiento' => '1',
                    'prueba_funcionamiento_detalle' => 'Frenado probado en carretera',
                ],
            ],
            'evidencias_novedad' => [
                0 => [
                    UploadedFile::fake()->create('manual.pdf', 100, 'application/pdf'),
                    UploadedFile::fake()->create('reporte.xlsx', 100, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                ],
            ],
        ]);

        $acta = ActaTaller::with('novedades.evidencias')->firstOrFail();
        $response->assertRedirect(route('flota.actas-taller.show', $acta));
        $novedad = $acta->novedades->first();

        $this->assertSame('Preventiva', $novedad->categoria);
        $this->assertSame('Taller Interno', $novedad->lugar_intervencion);
        $this->assertSame('Sistema de frenos', $novedad->sistemas_requieren_intervencion);
        $this->assertSame('Se reemplazaron las pastillas.', $novedad->observacion_solucion);
        $this->assertSame('en_revision', $novedad->estado);
        $this->assertTrue($novedad->sustitucion_componentes);
        $this->assertSame('Pastillas de freno delanteras', $novedad->sustitucion_componentes_detalle);
        $this->assertFalse($novedad->ajustes_calibraciones);
        $this->assertTrue($novedad->prueba_funcionamiento);
        $this->assertSame('Frenado probado en carretera', $novedad->prueba_funcionamiento_detalle);
        $this->assertCount(2, $novedad->evidencias, 'Los archivos adjuntos deben guardarse y vincularse a la novedad.');
        $this->assertSame($acta->id, $novedad->evidencias->first()->acta_taller_id);
        $this->assertSame(['manual.pdf', 'reporte.xlsx'], $novedad->evidencias->pluck('etiqueta')->all());
        $novedad->evidencias->each(fn ($evidencia) => Storage::disk('public')->assertExists($evidencia->path));

        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertInertia(fn ($page) => $page
                ->where('acta.novedades.0.sustitucion_componentes_detalle', 'Pastillas de freno delanteras')
                ->where('acta.novedades.0.prueba_funcionamiento_detalle', 'Frenado probado en carretera')
                ->where('acta.novedades.0.sistemas_requieren_intervencion', 'Sistema de frenos')
                ->where('acta.novedades.0.observacion_solucion', 'Se reemplazaron las pastillas.')
                ->where('acta.novedades.0.evidencias.0.nombre', 'manual.pdf')
                ->where('acta.novedades.0.evidencias.1.nombre', 'reporte.xlsx'));
    }

    public function test_store_rechaza_imagenes_como_evidencia_de_una_novedad(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'novedades' => [
                ['titulo' => 'Freno delantero desgastado'],
            ],
            'evidencias_novedad' => [
                0 => [UploadedFile::fake()->image('freno.jpg')],
            ],
        ])->assertSessionHasErrors('evidencias_novedad.0.0');

        $this->assertDatabaseCount('actas_taller', 0);
    }

    public function test_store_exige_detalle_por_novedad_cuando_la_respuesta_es_si(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'novedades' => [
                [
                    'titulo' => 'Cambio de frenos',
                    'sustitucion_componentes' => '1',
                ],
            ],
        ])->assertSessionHasErrors('novedades.0.sustitucion_componentes_detalle');

        $this->assertDatabaseCount('actas_taller', 0);
    }

    public function test_store_usa_el_usuario_autenticado_y_separa_fecha_y_hora_de_ingreso(): void
    {
        $user = $this->actingAsFlota();
        $user->update(['identification_number' => '987654321']);
        $colaborador = Colaborador::create([
            'user_id' => $user->id,
            'cedula' => '987654321',
            'nombres' => 'Mary',
            'apellidos' => 'Salazar',
            'cargo' => 'Auxiliar administrativa',
            'celular_1' => '3001234567',
            'centro' => 'UD',
        ]);
        $this->crearVehiculo('ABC123');

        $this->actingAs($user)->get(route('flota.actas-taller.create', ['centro' => 'UD']))
            ->assertInertia(fn ($page) => $page
                ->where('usuario_nombre', $user->name)
                ->where('usuario_identificacion', $colaborador->cedula)
                ->where('usuario_cargo', $colaborador->cargo)
                ->where('usuario_telefono', $colaborador->celular_1)
                ->where('colaboradores.0.id', $colaborador->id)
                ->where('colaborador_actual_id', $colaborador->id));

        $response = $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_ingreso' => '2026-03-16',
            'hora_ingreso' => '14:30',
            'nombre_entrega' => 'Mary Salazar',
            'colaborador_id' => $colaborador->id,
            'quien_reporta' => 'Usuario alterado',
            'identificacion_entrega' => '000000000',
            'cargo_entrega' => 'Cargo alterado',
        ]);

        $acta = ActaTaller::firstOrFail();
        $response->assertRedirect(route('flota.actas-taller.show', $acta));
        $this->assertSame($colaborador->id, $acta->colaborador_id);
        $this->assertSame($user->name, $acta->quien_reporta);
        $this->assertSame($colaborador->cedula, $acta->identificacion_entrega);
        $this->assertSame($colaborador->cargo, $acta->cargo_entrega);
        $this->assertSame($colaborador->celular_1, $acta->telefono_entrega);
        $this->assertSame('2026-03-16 14:30', $acta->fecha_entrega->format('Y-m-d H:i'));
        $this->assertSame('2026-03-16 14:30', $acta->hora_entrega->format('Y-m-d H:i'));

        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertInertia(fn ($page) => $page
                ->where('acta.colaborador.nombre_completo', 'Mary Salazar')
                ->where('acta.colaborador.cargo', $colaborador->cargo));
    }

    public function test_update_agrega_una_foto_a_una_novedad_existente(): void
    {
        Storage::fake('public');
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');

        $acta = ActaTaller::create([
            'numero_acta' => ActaTaller::generarNumero(),
            'placa' => 'ABC123',
            'fecha_entrega' => now(),
            'estado_acta' => ActaTaller::ESTADO_EN_TALLER,
            'user_id' => $user->id,
        ]);
        $novedad = $acta->novedades()->create([
            'titulo' => 'Luz trasera fundida',
            'orden' => 0,
        ]);

        $response = $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'novedades' => [
                [
                    'id' => $novedad->id,
                    'titulo' => 'Luz trasera fundida',
                    'categoria' => 'Correctiva',
                    'lugar_intervencion' => 'Taller externo',
                    'sistemas_requieren_intervencion' => 'Sistema eléctrico',
                    'observacion_solucion' => 'Se cambió el cableado.',
                    'sustitucion_componentes' => '1',
                    'sustitucion_componentes_detalle' => 'Cambio de cableado',
                    'ajustes_calibraciones' => '1',
                    'ajustes_calibraciones_detalle' => 'Ajuste de tensión',
                    'prueba_funcionamiento' => '0',
                ],
            ],
            'evidencias_novedad' => [
                0 => [UploadedFile::fake()->create('ajuste.xls', 100, 'application/vnd.ms-excel')],
            ],
        ]);

        $response->assertRedirect();

        $novedad->refresh();
        $this->assertSame('Correctiva', $novedad->categoria);
        $this->assertSame('Taller externo', $novedad->lugar_intervencion);
        $this->assertSame('Sistema eléctrico', $novedad->sistemas_requieren_intervencion);
        $this->assertSame('Se cambió el cableado.', $novedad->observacion_solucion);
        $this->assertTrue($novedad->sustitucion_componentes);
        $this->assertSame('Cambio de cableado', $novedad->sustitucion_componentes_detalle);
        $this->assertTrue($novedad->ajustes_calibraciones);
        $this->assertSame('Ajuste de tensión', $novedad->ajustes_calibraciones_detalle);
        $this->assertFalse($novedad->prueba_funcionamiento);
        $this->assertSame(1, ActaTallerEvidencia::where('novedad_id', $novedad->id)->count());
    }

    public function test_evidencia_general_no_se_repite_en_la_novedad_y_viceversa(): void
    {
        Storage::fake('public');
        $user = $this->actingAsFlota();
        $this->crearVehiculo('ABC123');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'novedades' => [
                ['titulo' => 'Espejo roto'],
            ],
            'evidencias' => [UploadedFile::fake()->image('general.jpg')],
            'evidencias_novedad' => [
                0 => [UploadedFile::fake()->create('espejo.pdf', 100, 'application/pdf')],
            ],
        ]);

        $acta = ActaTaller::firstOrFail();

        $response = $this->actingAs($user)->get(route('flota.actas-taller.show', $acta));

        $response->assertInertia(function ($page) {
            $page->has('acta.evidencias', 1)
                ->has('acta.novedades.0.evidencias', 1);
        });
    }
}
