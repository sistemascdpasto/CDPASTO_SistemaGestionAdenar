<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\OpcionCatalogo;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OpcionCatalogoControllerTest extends TestCase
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

    public function test_arl_in_use_cannot_be_deleted_or_cleared_on_colaboradores(): void
    {
        $user = $this->genteUser();
        $arl = OpcionCatalogo::create([
            'categoria' => 'arl',
            'nombre' => 'YYY',
            'es_personalizado' => true,
        ]);
        Colaborador::create([
            'cedula' => '900100400',
            'nombres' => 'Colaborador',
            'apellidos' => 'Con ARL',
            'arl' => 'YYY',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $arl))
            ->assertSessionHasErrors('opcionCatalogo');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $arl->id]);
        $this->assertDatabaseHas('colaboradores', ['cedula' => '900100400', 'arl' => 'YYY']);
    }

    public function test_unused_arl_can_be_deleted(): void
    {
        $user = $this->genteUser();
        $arl = OpcionCatalogo::create([
            'categoria' => 'arl',
            'nombre' => 'YYY',
            'es_personalizado' => true,
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $arl))
            ->assertRedirect();

        $this->assertDatabaseMissing('opciones_catalogo', ['id' => $arl->id]);
    }
}
