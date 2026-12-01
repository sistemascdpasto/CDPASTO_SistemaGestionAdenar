<?php

namespace Tests\Feature\Reparto;

use App\Models\Reparto\CompensacionVariable;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CompensacionVariableCentroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Reparto', 'web');
    }

    private function usuarioReparto(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Reparto');

        return $user;
    }

    private function crearColaborador(string $cedula, string $area, string $centro): void
    {
        Colaborador::create([
            'cedula' => $cedula,
            'nombres' => "Colaborador {$cedula}",
            'apellidos' => 'Prueba',
            'cargo' => 'CONDUCTOR',
            'area' => $area,
            'centro' => $centro,
            'is_active' => true,
        ]);
    }

    private function crearCompensacion(string $cedula, string $nombre, float $pago): void
    {
        CompensacionVariable::create([
            'anio' => 2026,
            'mes' => 'Enero',
            'identificador' => $cedula,
            'nombre' => $nombre,
            'cargo' => 'CONDUCTOR',
            'adherencia_gp' => '95%',
            'market_refusals' => '2 POCs',
            'porcentaje_rechazos' => 2,
            'habilitadores' => 1,
            'dias_trabajados' => 20,
            'salario_variable' => $pago * 2,
            'pago_variable_dt' => $pago,
            'total_pago' => $pago,
        ]);
    }

    public function test_index_solo_muestra_y_calcula_operativos_del_centro_seleccionado(): void
    {
        $this->crearColaborador('10001', 'Operativa', 'uc');
        $this->crearColaborador('10002', 'OPERATIVA', 'UD');
        $this->crearColaborador('10003', 'Administrativa', 'UC');
        $this->crearCompensacion('10001', 'Operativa UC', 100);
        $this->crearCompensacion('10002', 'Operativa UD', 500);
        $this->crearCompensacion('10003', 'Administrativa UC', 900);
        $this->crearCompensacion('10004', 'Sin colaborador', 200);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.compensacion-variable.index', ['centro_plan' => 'uc']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', 'UC')
                ->where('data.total', 1)
                ->where('data.data.0.nombre', 'Operativa UC')
                ->where('indicadores.total_registros', 1)
                ->where('indicadores.total_salario_variable', 200)
                ->where('indicadores.total_pago_variable_dt', 100)
                ->where('catalogos.nombres', ['Operativa UC'])
            );
    }

    public function test_index_no_muestra_resultados_antes_de_seleccionar_centro(): void
    {
        $this->crearColaborador('10001', 'OPERATIVA', 'UC');
        $this->crearCompensacion('10001', 'Operativa UC', 100);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.compensacion-variable.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', '')
                ->where('data.total', 0)
                ->where('indicadores.total_registros', 0)
                ->where('indicadores.total_pago_variable_dt', 0)
                ->where('catalogos.nombres', [])
            );
    }

    public function test_exportar_y_detalle_respetan_area_y_centro(): void
    {
        $this->crearColaborador('10001', 'OPERATIVA', 'UC');
        $this->crearColaborador('10002', 'OPERATIVA', 'UD');
        $this->crearColaborador('10003', 'ADMINISTRATIVA', 'UC');
        $this->crearCompensacion('10001', 'Operativa UC', 100);
        $this->crearCompensacion('10002', 'Operativa UD', 500);
        $this->crearCompensacion('10003', 'Administrativa UC', 900);

        $user = $this->usuarioReparto();
        $export = $this->actingAs($user)
            ->get(route('reparto.compensacion-variable.exportar', ['centro_plan' => 'UC']));

        $export->assertOk();
        $contenido = $export->streamedContent();
        $this->assertStringContainsString('Operativa UC', $contenido);
        $this->assertStringNotContainsString('Operativa UD', $contenido);
        $this->assertStringNotContainsString('Administrativa UC', $contenido);

        $this->get(route('reparto.compensacion-variable.detalle', [
            'identificador' => '10001',
            'centro_plan' => 'UC',
        ]))->assertOk()->assertJsonPath('colaborador.identificador', '10001');

        $this->get(route('reparto.compensacion-variable.detalle', [
            'identificador' => '10003',
            'centro_plan' => 'UC',
        ]))->assertNotFound();

        $this->get(route('reparto.compensacion-variable.detalle', [
            'identificador' => '10001',
            'centro_plan' => 'UD',
        ]))->assertNotFound();
    }
}
