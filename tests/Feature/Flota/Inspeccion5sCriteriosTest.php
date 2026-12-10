<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Inspeccion5sCriteriosTest extends TestCase
{
    use RefreshDatabase;

    private const CRITERIOS = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'];

    public function test_store_requires_corrective_action_for_no_and_sets_authenticated_responsible(): void
    {
        [$user, $colaborador] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion(now('America/Bogota')->toDateString(), $colaborador);

        $criterios = $this->criteriosFormulario();
        $criterios['seiri'] = ['resultado' => false, 'accion_correctiva' => ''];

        $this->actingAs($user)
            ->from(route('flota.inspecciones-5s.index'))
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'criterios' => $criterios,
            ])
            ->assertRedirect(route('flota.inspecciones-5s.index'))
            ->assertSessionHasErrors('criterios.seiri.accion_correctiva');

        $criterios['seiri']['accion_correctiva'] = 'Ajustar los elementos sueltos';

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [
                'modulacion_id' => $modulacion->id,
                'modulacion_item_id' => $item->id,
                'fecha' => $modulacion->fecha,
                'criterios' => $criterios,
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertSame(5, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 'seiri',
            'resultado' => false,
            'accion_correctiva' => 'Ajustar los elementos sueltos',
            'responsable_id' => $user->id,
        ]);
    }

    public function test_flota_can_edit_an_old_inspection_without_losing_its_corrective_action(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Flota', 'web'));
        $fecha = now('America/Bogota')->subDay()->toDateString();
        [, $item, $inspeccion] = $this->crearInspeccionExistente($fecha);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.edit', $inspeccion->id))
            ->assertOk();

        $criterios = $this->criteriosFormulario();
        $criterios['seiri'] = ['resultado' => false, 'accion_correctiva' => 'Conservar esta acción'];

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $criterios,
                'observaciones_generales' => 'Revisión por Flota',
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 'seiri',
            'resultado' => false,
            'accion_correctiva' => 'Conservar esta acción',
            'responsable_id' => $user->id,
        ]);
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
            'placa' => $item->placa,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $driver->colaborador->id,
            'colaborador_nombres' => $driver->name,
        ]);
        $inspeccion->criterios()->create([
            'criterio' => 'seiri',
            'resultado' => false,
            'accion_correctiva' => 'Asegurar la carga',
            'responsable_id' => $driver->id,
        ]);

        $this->actingAs($crewUser)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('inspeccion.cinco_s.seiri.accion_correctiva', 'Asegurar la carga')
                ->where('inspeccion.cinco_s.seiri.responsable_nombre', $driver->name)
            );
    }

    public function test_migration_resumes_when_criteria_table_exists_from_a_failed_attempt(): void
    {
        [$user, , $inspeccion] = $this->crearInspeccionExistente(now('America/Bogota')->subDay()->toDateString());
        $inspeccion->criterios()->delete();

        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            foreach (self::CRITERIOS as $criterio) {
                $table->boolean("{$criterio}_ok")->default(true);
                $table->string("{$criterio}_observacion", 500)->nullable();
            }
        });

        $valoresLegacy = [];
        foreach (self::CRITERIOS as $criterio) {
            $valoresLegacy["{$criterio}_ok"] = $criterio !== 'seiri';
            $valoresLegacy["{$criterio}_observacion"] = $criterio === 'seiri'
                ? 'Acción migrada'
                : null;
        }
        DB::table('vehiculo_inspecciones_5s')->where('id', $inspeccion->id)->update($valoresLegacy);

        $migration = require database_path('migrations/2026_12_10_100000_create_vehiculo_inspeccion_5s_criterios_table.php');
        $migration->up();

        $this->assertSame(5, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 'seiri',
            'resultado' => false,
            'accion_correctiva' => 'Acción migrada',
            'responsable_id' => $user->id,
        ]);
        $this->assertFalse(Schema::hasColumn('vehiculo_inspecciones_5s', 'seiri_ok'));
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
            'colaborador_id' => $conductor->id,
            'cedula' => $conductor->cedula,
            'nombres' => $conductor->nombre_completo,
            'tripulacion' => $tripulacion,
        ]);

        return [$modulacion, $item];
    }

    private function crearInspeccionExistente(string $fecha): array
    {
        [$user, $conductor] = $this->crearUsuarioConColaborador('Conductor', 'Reparto');
        [$modulacion, $item] = $this->crearPlaneacion($fecha, $conductor);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'placa' => $item->placa,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductor->id,
            'colaborador_nombres' => $user->name,
        ]);
        $inspeccion->criterios()->create([
            'criterio' => 'seiri',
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

    private function criteriosFormulario(): array
    {
        return collect(self::CRITERIOS)
            ->mapWithKeys(fn (string $criterio) => [
                $criterio => ['resultado' => true, 'accion_correctiva' => ''],
            ])
            ->all();
    }
}
