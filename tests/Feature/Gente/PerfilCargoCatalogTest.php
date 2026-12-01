<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\Cargo;
use App\Models\Gente\PerfilCargo;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use App\Models\User;
use App\Services\Seguridad\ColaboradorCatalogoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PerfilCargoCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_perfil_con_nombre_y_observaciones_se_agrega_al_catalogo_del_select(): void
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        Cargo::create([
            'nombre' => 'CONDUCTOR',
            'perfil' => 'Perfil legado con funciones de conducción.',
        ]);

        $this->actingAs($user)
            ->post(route('gente.perfiles-cargos.store'), [
                'nombre' => 'Perfil de reparto',
                'observaciones' => 'Apoyar las actividades de reparto y entrega.',
            ])
            ->assertRedirect();

        $perfil = PerfilCargo::query()->where('nombre', 'Perfil de reparto')->firstOrFail();
        $this->assertModelExists($perfil);
        $this->assertSame('Apoyar las actividades de reparto y entrega.', $perfil->observaciones);

        $opciones = app(ColaboradorCatalogoService::class)->perfilesCargos();
        $this->assertSame('Apoyar las actividades de reparto y entrega.', $opciones['Perfil de reparto']);
        $this->assertSame('Perfil legado con funciones de conducción.', $opciones['CONDUCTOR']);
    }

    public function test_editar_y_eliminar_perfil_actualiza_sus_referencias_y_conserva_el_texto_historico(): void
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        $perfil = PerfilCargo::create([
            'nombre' => 'Perfil anterior',
            'observaciones' => 'Funciones anteriores.',
        ]);
        $colaborador = Colaborador::create([
            'cedula' => '900100701',
            'nombres' => 'Perfil',
            'apellidos' => 'Catalogo',
        ]);
        $historial = ColaboradorCargo::create([
            'colaborador_id' => $colaborador->id,
            'cargo' => 'AUXILIAR',
            'perfil_nombre' => 'Perfil anterior',
            'perfil' => 'Funciones anteriores.',
            'fecha_inicio' => '2026-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.perfiles-cargos.update', $perfil), [
                'nombre' => 'Perfil actualizado',
                'observaciones' => 'Funciones actualizadas.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('colaborador_cargos', [
            'id' => $historial->id,
            'perfil_nombre' => 'Perfil actualizado',
            'perfil' => 'Funciones actualizadas.',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.perfiles-cargos.destroy', $perfil))
            ->assertRedirect();

        $this->assertDatabaseHas('colaborador_cargos', [
            'id' => $historial->id,
            'perfil_nombre' => null,
            'perfil' => 'Funciones actualizadas.',
        ]);
        $this->assertDatabaseMissing('perfiles_cargos', ['id' => $perfil->id]);
    }
}
