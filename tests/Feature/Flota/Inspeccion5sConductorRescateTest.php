<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sTripulante;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Inspeccion5sConductorRescateTest extends TestCase
{
    use RefreshDatabase;

    public function test_flota_can_select_rescue_driver_when_recording_a_pending_inspection(): void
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
                ->where('conductor_rescate_id', null)
                ->where('conductores_rescate.0.id', $conductorRescate->id));

        $this->actingAs($flota)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'conductor_rescate_id' => $conductorRescate->id,
                'firma_flota' => UploadedFile::fake()->image('firma.png'),
                'criterios' => $this->criteriosFormulario(),
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_tripulantes', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $conductorRescate->id,
        ]);
    }

    public function test_flota_can_correct_rescue_driver_and_rejects_invalid_rescue_drivers(): void
    {
        $flota = $this->crearUsuarioConRol('Flota');
        $conductorRuta = $this->crearConductor('Ruta');
        $conductorRescateAnterior = $this->crearConductor('Rescate anterior');
        $conductorRescateNuevo = $this->crearConductor('Rescate nuevo');
        $auxiliar = $this->crearConductor('Auxiliar', 'Auxiliar de Reparto');
        $conductorInactivo = $this->crearConductor('Conductor inactivo', 'Conductor', false);
        [$modulacion, $item] = $this->crearPlaneacion($conductorRuta);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $this->vehiculoId($item->placa),
            'fecha' => $modulacion->fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductorRuta->id,
        ]);
        $inspeccion->tripulantes()->create(['colaborador_id' => $conductorRuta->id]);
        $inspeccion->tripulantes()->create(['colaborador_id' => $conductorRescateAnterior->id]);

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'conductor_rescate_id' => $conductorRescateNuevo->id,
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $this->assertDatabaseHas('vehiculo_inspeccion_5s_tripulantes', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $conductorRescateNuevo->id,
        ]);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conductor_rescate_id', $conductorRescateNuevo->id)
                ->where('tripulantes.1.nombres', $conductorRescateNuevo->nombre_completo));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $modulacion->fecha,
                'fecha_hasta' => $modulacion->fecha,
                'colaborador' => $conductorRescateNuevo->nombre_completo,
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('inspecciones.data.0.colaborador_nombres', $conductorRuta->nombre_completo));

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'conductor_rescate_id' => $auxiliar->id,
            ])
            ->assertSessionHasErrors('conductor_rescate_id');

        $this->actingAs($flota)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'conductor_rescate_id' => $conductorInactivo->id,
            ])
            ->assertSessionHasErrors('conductor_rescate_id');

        $this->assertTrue(
            $inspeccion->fresh()->tripulantes()
                ->where('colaborador_id', $conductorRescateNuevo->id)
                ->exists()
        );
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
