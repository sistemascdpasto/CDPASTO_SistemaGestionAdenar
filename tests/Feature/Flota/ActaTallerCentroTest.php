<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\ActaTaller;
use App\Models\Flota\Vehiculo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActaTallerCentroTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsFlota(): User
    {
        $role = Role::firstOrCreate(['name' => 'Flota', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function crearVehiculo(string $placa, string $centro): Vehiculo
    {
        return Vehiculo::create([
            'placa' => $placa,
            'centro' => $centro,
            'is_active' => true,
        ]);
    }

    private function crearActa(string $placa): ActaTaller
    {
        return ActaTaller::create([
            'numero_acta' => ActaTaller::generarNumero(),
            'placa' => $placa,
            'fecha_entrega' => now(),
            'estado_acta' => ActaTaller::ESTADO_EN_TALLER,
        ]);
    }

    public function test_index_y_dashboard_solo_muestran_actas_del_centro_seleccionado(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');
        $this->crearActa('UC123');
        $this->crearActa('UD123');

        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro', 'UC')
                ->where('actas.total', 1)
                ->where('actas.data.0.placa', 'UC123')
                ->where('vehiculos.0', 'UC123'));

        $this->actingAs($user)->get(route('flota.actas-taller.dashboard', [
            'centro' => 'UC',
            'desde' => now()->startOfMonth()->toDateString(),
            'hasta' => now()->toDateString(),
        ]))->assertInertia(fn ($page) => $page
            ->where('filters.centro', 'UC')
            ->where('kpis.actas_creadas', 1));
    }

    public function test_el_acta_sigue_el_centro_actual_de_su_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $vehiculo = $this->crearVehiculo('UC123', 'UC');
        $this->crearActa('UC123');

        $vehiculo->update(['centro' => 'UD']);

        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page->where('actas.total', 0));
        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UD']))
            ->assertInertia(fn ($page) => $page
                ->where('actas.total', 1)
                ->where('actas.data.0.placa', 'UC123'));
    }

    public function test_store_rechaza_placas_de_otro_centro_o_sin_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UD123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('placa');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'CARRETA1',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('placa');

        $this->assertDatabaseCount('actas_taller', 0);
    }

    public function test_no_se_puede_cambiar_un_acta_a_un_vehiculo_de_otro_centro(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');
        $acta = $this->crearActa('UC123');

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'placa' => 'UD123',
        ])->assertSessionHasErrors('placa');

        $this->assertSame('UC123', $acta->fresh()->placa);
    }

    public function test_actas_legacy_sin_un_vehiculo_uc_ud_no_se_pueden_abrir(): void
    {
        $user = $this->actingAsFlota();
        $acta = $this->crearActa('CARRETA1');

        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertNotFound();
    }
}
