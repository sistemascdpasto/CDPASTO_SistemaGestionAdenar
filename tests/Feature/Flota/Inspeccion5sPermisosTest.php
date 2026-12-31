<?php

namespace Tests\Feature\Flota;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Inspeccion5sPermisosTest extends TestCase
{
    use RefreshDatabase;

    public function test_tripulante_que_no_es_conductor_no_puede_abrir_ni_enviar_el_formulario(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Reparto', 'web'));

        Colaborador::create([
            'user_id' => $user->id,
            'cedula' => '1002003004',
            'nombres' => 'Laura',
            'apellidos' => 'Auxiliar',
            'cargo' => 'Auxiliar de Reparto',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('flota.inspecciones-5s.create', [
                'modulacion_item_id' => 1,
                'fecha' => now('America/Bogota')->toDateString(),
            ]))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('flota.inspecciones-5s.store'), [])
            ->assertForbidden();
    }

    public function test_flota_y_administracion_entran_directamente_al_historial(): void
    {
        foreach (['Flota', 'Administrador'] as $nombreRol) {
            $user = User::factory()->create();
            $user->assignRole(Role::findOrCreate($nombreRol, 'web'));

            $this->actingAs($user)
                ->get(route('flota.inspecciones-5s.index', ['fecha' => '2026-12-10']))
                ->assertRedirect(route('flota.inspecciones-5s.historial'));
        }
    }

    public function test_historial_rechaza_rangos_futuros_o_invertidos(): void
    {
        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $hoy = now('America/Bogota')->toDateString();
        $manana = now('America/Bogota')->addDay()->toDateString();

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $manana,
                'fecha_hasta' => $manana,
            ]))
            ->assertSessionHasErrors(['fecha_desde', 'fecha_hasta']);

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.historial', [
                'fecha_desde' => $hoy,
                'fecha_hasta' => '2026-12-17',
            ]))
            ->assertSessionHasErrors(['fecha_hasta']);
    }

    public function test_create_requires_item_and_date(): void
    {
        $flota = User::factory()->create();
        $flota->assignRole(Role::findOrCreate('Flota', 'web'));

        $this->actingAs($flota)
            ->get(route('flota.inspecciones-5s.create'))
            ->assertSessionHasErrors(['modulacion_item_id', 'fecha']);
    }
}
