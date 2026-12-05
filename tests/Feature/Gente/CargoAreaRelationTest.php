<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\Cargo;
use App\Models\GeovictoriaAsistencia;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\OpcionCatalogo;
use App\Models\Seguridad\CargoExamen;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EncuestaMorbilidad;
use App\Models\Seguridad\Examen;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoAreaRelationTest extends TestCase
{
    use RefreshDatabase;

    private function genteUser(): User
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        return $user;
    }

    public function test_catalog_exposes_each_cargos_area_mapping(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', [
                'colaborador' => Colaborador::create([
                    'cedula' => '900100300',
                    'nombres' => 'Cargo',
                    'apellidos' => 'Área',
                    'cargo' => 'CONDUCTOR',
                    'area' => 'Operativa',
                    'is_active' => true,
                    'estado_registro' => 'completo',
                    'wizard_step' => 4,
                ]),
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('catalogos.areasPorCargo.CONDUCTOR', 'OPERATIVA')
            );
    }

    public function test_catalog_configuration_lists_legacy_cargos_so_they_can_be_associated(): void
    {
        $user = $this->genteUser();
        Colaborador::create([
            'cedula' => '900100303',
            'nombres' => 'Cargo',
            'apellidos' => 'Legado',
            'cargo' => 'AUXILIAR DE RUTA',
            'area' => 'Operativa',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)
            ->get(route('gente.configuracion-catalogo.index'))
            ->assertInertia(fn ($page) => $page
                ->where('cargos.0.nombre', 'AUXILIAR DE RUTA')
                ->where('cargos.0.area', null)
            );
    }

    public function test_cargo_rename_and_delete_update_contract_references(): void
    {
        $user = $this->genteUser();
        $cargo = Cargo::create(['nombre' => 'AUXILIAR', 'area' => 'Operativa']);
        $colaborador = Colaborador::create([
            'cedula' => '900100305',
            'nombres' => 'Cargo',
            'apellidos' => 'Contrato',
            'cargo' => 'AUXILIAR',
            'area' => 'Operativa',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'FIJO',
            'cargo' => 'AUXILIAR',
            'area' => 'Operativa',
        ]);
        $asistencia = GeovictoriaAsistencia::create([
            'identificador' => '900100305',
            'fecha' => '2026-01-01',
            'cargo' => 'AUXILIAR',
        ]);
        $encuesta = EncuestaMorbilidad::create([
            'colaborador_id' => $colaborador->id,
            'fecha_hora' => now(),
            'cargo_paso1' => 'AUXILIAR',
        ]);
        $examen = Examen::create(['nombre' => 'Examen de cargo']);
        $matriz = CargoExamen::create([
            'cargo' => 'AUXILIAR',
            'examen_id' => $examen->id,
            'tipo_evaluacion' => 'ingreso',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.cargos.update', $cargo), [
                'nombre' => 'AUXILIAR DE RUTA',
                'area' => 'OPERATIVA',
                'valor_cvd' => null,
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('colaborador_contratos', [
            'id' => $contrato->id,
            'cargo' => 'AUXILIAR DE RUTA',
        ]);
        $this->assertDatabaseHas('geovictoria_asistencias', [
            'id' => $asistencia->id,
            'cargo' => 'AUXILIAR DE RUTA',
        ]);
        $this->assertDatabaseHas('encuestas_morbilidad', [
            'id' => $encuesta->id,
            'cargo_paso1' => 'AUXILIAR DE RUTA',
        ]);
        $this->assertDatabaseHas('cargo_examenes', [
            'id' => $matriz->id,
            'cargo' => 'AUXILIAR DE RUTA',
        ]);
        $this->assertSame('AUXILIAR DE RUTA', Cargo::nombreCanonico('AUXILIAR'));

        $catalogos = app(\App\Services\Seguridad\ColaboradorCatalogoService::class);
        $catalogos->sincronizarCargosCatalogo(['AUXILIAR']);
        $this->assertContains('AUXILIAR DE RUTA', $catalogos->cargos());
        $this->assertNotContains('AUXILIAR', $catalogos->cargos());

        $this->actingAs($user)
            ->delete(route('gente.cargos.destroy', $cargo))
            ->assertRedirect();

        $this->assertDatabaseHas('colaborador_contratos', [
            'id' => $contrato->id,
            'cargo' => null,
        ]);
        $this->assertDatabaseHas('geovictoria_asistencias', [
            'id' => $asistencia->id,
            'cargo' => null,
        ]);
        $this->assertDatabaseHas('encuestas_morbilidad', [
            'id' => $encuesta->id,
            'cargo_paso1' => null,
        ]);
        $this->assertDatabaseMissing('cargo_examenes', ['cargo' => 'AUXILIAR DE RUTA']);
        $this->assertNull(Cargo::nombreCanonico('AUXILIAR'));
        $this->assertNotContains('AUXILIAR', $catalogos->cargos());
    }

    public function test_previous_job_is_not_a_managed_catalog_option(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100305',
            'nombres' => 'Cargo',
            'apellidos' => 'Anterior',
            'cargo_anterior' => 'Conductor',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $this->assertDatabaseHas('opciones_catalogo', [
            'categoria' => 'cargo_anterior',
            'nombre' => 'Conductor',
        ]);

        $this->actingAs($user)
            ->get(route('gente.configuracion-catalogo.index'))
            ->assertInertia(fn ($page) => $page
                ->missing('opcionesPorCategoria.cargo_anterior')
            );

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->missing('catalogos.cargosAnteriores')
                ->where('colaborador.cargo_anterior', 'Conductor')
            );

        $this->actingAs($user)
            ->post(route('gente.opciones-catalogo.store'), [
                'categoria' => 'cargo_anterior',
                'nombre' => 'Cargo no permitido',
            ])
            ->assertSessionHasErrors('categoria');
    }

    public function test_paso3_rejects_a_cargo_area_pair_that_disagrees_with_catalog(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        Cargo::create(['nombre' => 'SECRETARIA', 'area' => 'Administrativa']);
        $colaborador = Colaborador::create([
            'cedula' => '900100301',
            'nombres' => 'Cargo',
            'apellidos' => 'Inconsistente',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), [
                'cargo' => 'SECRETARIA',
                'area' => 'Operativa',
            ])
            ->assertSessionHasErrors('cargo');

        $this->assertSame('CONDUCTOR', $colaborador->fresh()->cargo);
        $this->assertSame('OPERATIVA', $colaborador->fresh()->area);
    }

    public function test_editing_a_cargo_history_rejects_an_area_mismatch(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        Cargo::create(['nombre' => 'ADMINISTRADOR', 'area' => 'Administrativa']);
        $colaborador = Colaborador::create([
            'cedula' => '900100304',
            'nombres' => 'Cargo',
            'apellidos' => 'Historial',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'activo',
        ]);
        $cargoHistorial = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.cargos.update', [
                'colaborador' => $colaborador,
                'cargo' => $cargoHistorial,
            ]), [
                'cargo' => 'ADMINISTRADOR',
                'area' => 'Operativa',
                'fecha_inicio' => '2025-01-01',
                'estado' => 'ACTIVO',
            ])
            ->assertSessionHasErrors('cargo');

        $this->assertSame('CONDUCTOR', $cargoHistorial->fresh()->cargo);
    }

    public function test_changing_catalog_area_updates_active_assignments_but_preserves_history(): void
    {
        $user = $this->genteUser();
        OpcionCatalogo::query()
            ->where('categoria', 'area')
            ->where('nombre', 'ADMINISTRATIVA')
            ->update(['nombre' => 'Administrativa']);
        OpcionCatalogo::query()
            ->where('categoria', 'area')
            ->where('nombre', 'OPERATIVA')
            ->update(['nombre' => 'Operativa']);

        $this->assertSame(['ADMINISTRATIVA', 'OPERATIVA'], OpcionCatalogo::opcionesDe('area'));

        $cargo = Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $colaborador = Colaborador::create([
            'cedula' => '900100302',
            'nombres' => 'Cargo',
            'apellidos' => 'Activo',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $cargoActivo = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);
        $cargoHistorico = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2024-01-01',
            'fecha_fin' => '2024-12-31',
            'estado' => 'INACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.cargos.update', $cargo), [
                'nombre' => 'CONDUCTOR',
                'area' => 'Administrativa',
                'valor_cvd' => null,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('ADMINISTRATIVA', $colaborador->fresh()->area);
        $this->assertSame('ADMINISTRATIVA', $cargoActivo->fresh()->area);
        $this->assertSame('OPERATIVA', $cargoHistorico->fresh()->area);
    }
}
