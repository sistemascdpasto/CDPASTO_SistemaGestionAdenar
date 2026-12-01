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

    public function test_store_guarda_la_foto_adjunta_a_una_novedad_puntual(): void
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
                    'sustitucion_componentes' => '1',
                    'ajustes_calibraciones' => '0',
                    'prueba_funcionamiento' => '1',
                ],
            ],
            'evidencias_novedad' => [
                0 => [UploadedFile::fake()->image('freno.jpg')],
            ],
            'etiquetas_novedad' => [
                0 => ['Vista frontal'],
            ],
        ]);

        $response->assertRedirect(route('flota.actas-taller.index', ['centro' => 'UD']));

        $acta = ActaTaller::with('novedades.evidencias')->firstOrFail();
        $novedad = $acta->novedades->first();

        $this->assertSame('Preventiva', $novedad->categoria);
        $this->assertSame('Taller Interno', $novedad->lugar_intervencion);
        $this->assertSame('Sistema de frenos', $novedad->sistemas_requieren_intervencion);
        $this->assertSame('Se reemplazaron las pastillas.', $novedad->observacion_solucion);
        $this->assertTrue($novedad->sustitucion_componentes);
        $this->assertFalse($novedad->ajustes_calibraciones);
        $this->assertTrue($novedad->prueba_funcionamiento);
        $this->assertCount(1, $novedad->evidencias, 'La foto adjuntada a la novedad debe quedar guardada y vinculada a ella.');

        $evidencia = $novedad->evidencias->first();
        $this->assertSame($acta->id, $evidencia->acta_taller_id);
        $this->assertSame('Vista frontal', $evidencia->etiqueta);
        Storage::disk('public')->assertExists($evidencia->path);

        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertInertia(fn ($page) => $page
                ->where('acta.novedades.0.sistemas_requieren_intervencion', 'Sistema de frenos')
                ->where('acta.novedades.0.observacion_solucion', 'Se reemplazaron las pastillas.'));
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
        ]);
        $this->crearVehiculo('ABC123');

        $this->actingAs($user)->get(route('flota.actas-taller.create', ['centro' => 'UD']))
            ->assertInertia(fn ($page) => $page
                ->where('usuario_nombre', $user->name)
                ->where('usuario_identificacion', $colaborador->cedula)
                ->where('usuario_cargo', $colaborador->cargo)
                ->where('usuario_telefono', $colaborador->celular_1)
                ->missing('colaboradores'));

        $response = $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UD',
            'placa' => 'ABC123',
            'fecha_ingreso' => '2026-03-16',
            'hora_ingreso' => '14:30',
            'nombre_entrega' => $user->name,
            'colaborador_id' => 999,
            'quien_reporta' => 'Usuario alterado',
            'identificacion_entrega' => '000000000',
            'cargo_entrega' => 'Cargo alterado',
        ]);

        $response->assertRedirect(route('flota.actas-taller.index', ['centro' => 'UD']));

        $acta = ActaTaller::firstOrFail();
        $this->assertSame($colaborador->id, $acta->colaborador_id);
        $this->assertSame($user->name, $acta->quien_reporta);
        $this->assertSame($colaborador->cedula, $acta->identificacion_entrega);
        $this->assertSame($colaborador->cargo, $acta->cargo_entrega);
        $this->assertSame($colaborador->celular_1, $acta->telefono_entrega);
        $this->assertSame('2026-03-16 14:30', $acta->fecha_entrega->format('Y-m-d H:i'));
        $this->assertSame('2026-03-16 14:30', $acta->hora_entrega->format('Y-m-d H:i'));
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
                    'ajustes_calibraciones' => '1',
                    'prueba_funcionamiento' => '0',
                ],
            ],
            'evidencias_novedad' => [
                0 => [UploadedFile::fake()->image('luz.jpg')],
            ],
        ]);

        $response->assertRedirect();

        $novedad->refresh();
        $this->assertSame('Correctiva', $novedad->categoria);
        $this->assertSame('Taller externo', $novedad->lugar_intervencion);
        $this->assertSame('Sistema eléctrico', $novedad->sistemas_requieren_intervencion);
        $this->assertSame('Se cambió el cableado.', $novedad->observacion_solucion);
        $this->assertTrue($novedad->sustitucion_componentes);
        $this->assertTrue($novedad->ajustes_calibraciones);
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
                0 => [UploadedFile::fake()->image('espejo.jpg')],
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
