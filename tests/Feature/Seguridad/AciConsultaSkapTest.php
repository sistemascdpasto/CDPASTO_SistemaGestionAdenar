<?php

namespace Tests\Feature\Seguridad;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AciConsultaSkapTest extends TestCase
{
    use RefreshDatabase;

    public function test_consultar_qr_redirige_a_reportes_aci(): void
    {
        $role = Role::create(['name' => 'Seguridad', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user)
            ->get(route('seguridad.acis.consultar-qr'))
            ->assertRedirect(route('seguridad.acis.index'));
    }
}
