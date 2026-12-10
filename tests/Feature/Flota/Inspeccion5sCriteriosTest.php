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

    private const CRITERIOS = [
        's1_c1', 's1_c2',
        's2_c1', 's2_c2',
        's3_c1', 's3_c2', 's3_c3',
        's4_c1', 's4_c2',
        's5_c1', 's5_c2',
    ];

    private const CRITERIOS_LEGACY = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'];

    public function test_store_requires_corrective_action_for_no_and_sets_authenticated_responsible(): void
    {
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
                'criterios' => $criterios,
            ])
            ->assertRedirect();

        $inspeccion = VehiculoInspeccion5s::query()->firstOrFail();
        $this->assertSame(11, $inspeccion->criterios()->count());
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 's1_c1',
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
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('catalogo_criterios.0.descripcion', 'La cabina está libre de objetos innecesarios o ajenos a la operación.')
                ->where('catalogo_criterios.10.descripcion', 'El conductor reporta oportunamente daños, faltantes o condiciones fuera del estándar.'));

        $criterios = $this->criteriosFormulario();
        $criterios['s1_c1'] = ['resultado' => false, 'accion_correctiva' => 'Conservar esta acción'];

        $this->actingAs($user)
            ->put(route('flota.inspecciones-5s.update', $inspeccion->id), [
                'criterios' => $criterios,
                'observaciones_generales' => 'Revisión por Flota',
            ])
            ->assertRedirect(route('flota.inspecciones-5s.show', $inspeccion->id));

        $this->assertDatabaseHas('vehiculo_inspeccion_5s_criterios', [
            'vehiculo_inspeccion_5s_id' => $inspeccion->id,
            'criterio' => 's1_c1',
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
            'criterio' => 's1_c1',
            'resultado' => false,
            'accion_correctiva' => 'Asegurar la carga',
            'responsable_id' => $driver->id,
        ]);

        $this->actingAs($crewUser)
            ->get(route('flota.inspecciones-5s.show', $inspeccion->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('inspeccion.cinco_s.s1_c1.accion_correctiva', 'Asegurar la carga')
                ->where('inspeccion.responsable_nombre', $driver->name)
                ->has('inspeccion.cinco_s', 11)
            );
    }

    public function test_migration_resumes_when_criteria_table_exists_from_a_failed_attempt(): void
    {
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
        $criteriosMigration = require database_path('migrations/2026_12_10_120000_expand_vehiculo_inspeccion_5s_criteria.php');
        $criteriosMigration->up();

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

    private function criteriosFormulario(): array
    {
        return collect(self::CRITERIOS)
            ->mapWithKeys(fn (string $criterio) => [
                $criterio => ['resultado' => true, 'accion_correctiva' => ''],
            ])
            ->all();
    }
}
