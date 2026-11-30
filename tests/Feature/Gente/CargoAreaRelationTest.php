<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\Cargo;
use App\Models\Seguridad\Colaborador;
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
                ->where('catalogos.areasPorCargo.CONDUCTOR', 'Operativa')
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
        $this->assertSame('Operativa', $colaborador->fresh()->area);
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

        $this->assertSame('Administrativa', $colaborador->fresh()->area);
        $this->assertSame('Administrativa', $cargoActivo->fresh()->area);
        $this->assertSame('Operativa', $cargoHistorico->fresh()->area);
    }
}
