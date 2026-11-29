<?php

namespace Tests\Feature\Reparto;

use App\Models\Reparto\CompensacionVariableDiaria;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CompensacionVariableDiariaCentroTest extends TestCase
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

    private function crearRegistro(string $placa, string $cedula, string $nombre): void
    {
        $fecha = now()->toDateString();

        CompensacionVariableDiaria::create([
            'fecha' => $fecha,
            'anio' => (int) now()->format('Y'),
            'mes' => now()->locale('es')->monthName,
            'placa' => $placa,
            'cedula' => $cedula,
            'nombre_completo' => $nombre,
            'cargo' => 'CONDUCTOR',
        ]);
    }

    private function crearPlaneacion(string $centro, string $placa): void
    {
        $modulacion = Modulacion::create([
            'fecha' => now()->toDateString(),
            'centro' => $centro,
        ]);

        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => $placa,
        ]);
    }

    private function crearDatosCentros(): void
    {
        $this->crearRegistro('UC100', '10001', 'Maria Solano');
        $this->crearRegistro('UC101', '10002', 'Zora Alvarez');
        $this->crearRegistro('UD200', '20002', 'Juan Perez');
        $this->crearRegistro('CO999', '30003', 'Registro sin planeacion');

        $this->crearPlaneacion('UC', 'UC100');
        $this->crearPlaneacion('UC', 'UC101');
        $this->crearPlaneacion('UD', 'UD200');
    }

    public function test_index_no_muestra_registros_sin_seleccionar_centro(): void
    {
        $this->crearDatosCentros();

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.compensacion-variable-diaria.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', '')
                ->where('data.total', 0)
                ->has('data.data', 0)
                ->where('catalogos.cargos', [])
            );
    }

    public function test_index_filtra_por_centro_colaborador_placa_y_planeacion(): void
    {
        $this->crearDatosCentros();
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.compensacion-variable-diaria.index', ['centro_plan' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', 'UC')
                ->where('data.total', 2)
                ->where('data.data.0.placa', 'UC100')
                ->where('catalogos.cargos', ['CONDUCTOR'])
            );

        $this->actingAs($user)
            ->get(route('reparto.compensacion-variable-diaria.index', [
                'centro_plan' => 'UC',
                'buscar_colaborador' => 'Maria',
                'placa' => 'UC1',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('data.total', 1)
                ->where('data.data.0.cedula', '10001')
            );

        $this->actingAs($user)
            ->get(route('reparto.compensacion-variable-diaria.index', [
                'centro_plan' => 'UC',
                'buscar_colaborador' => '10001',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('data.total', 1)
                ->where('data.data.0.nombre_completo', 'Maria Solano')
            );
    }

    public function test_exportar_exige_centro_y_exporta_solo_las_placas_planeadas_para_ese_centro(): void
    {
        $this->crearDatosCentros();
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.compensacion-variable-diaria.exportar'))
            ->assertRedirect()
            ->assertSessionHasErrors('centro_plan');

        $response = $this->actingAs($user)
            ->get(route('reparto.compensacion-variable-diaria.exportar', [
                'centro_plan' => 'UC',
                'buscar_colaborador' => 'Maria',
                'placa' => 'UC1',
            ]));

        $response->assertOk();
        $contenido = $response->streamedContent();

        $this->assertStringContainsString('UC100', $contenido);
        $this->assertStringNotContainsString('UC101', $contenido);
        $this->assertStringNotContainsString('UD200', $contenido);
        $this->assertStringNotContainsString('CO999', $contenido);
    }

    public function test_indicadores_por_cargo_usan_todo_el_rango_filtrado_y_no_solo_la_pagina(): void
    {
        $hoy = now()->toDateString();
        $ayer = now()->subDay()->toDateString();
        $modulacionHoy = Modulacion::create(['fecha' => $hoy, 'centro' => 'UC']);
        $modulacionAyer = Modulacion::create(['fecha' => $ayer, 'centro' => 'UC']);
        $cargos = [
            'CONDUCTOR' => ['conductores', 100],
            'RESPONSABLE DE REPARTO' => ['responsables', 50],
            'AUXILIAR DE REPARTO' => ['auxiliares', 25],
        ];

        $numero = 1;
        foreach ($cargos as $cargo => [$categoria, $valorVariable]) {
            for ($i = 0; $i < 10; $i++) {
                $placa = 'UC' . str_pad((string) $numero, 3, '0', STR_PAD_LEFT);
                ModulacionItem::create([
                    'modulacion_id' => $modulacionHoy->id,
                    'placa' => $placa,
                ]);
                CompensacionVariableDiaria::create([
                    'fecha' => $hoy,
                    'placa' => $placa,
                    'cedula' => (string) $numero,
                    'nombre_completo' => "{$categoria} {$numero}",
                    'cargo' => $cargo,
                    'valor_var' => $valorVariable,
                ]);
                $numero++;
            }

            $placa = 'UC' . str_pad((string) $numero, 3, '0', STR_PAD_LEFT);
            ModulacionItem::create([
                'modulacion_id' => $modulacionAyer->id,
                'placa' => $placa,
            ]);
            CompensacionVariableDiaria::create([
                'fecha' => $ayer,
                'placa' => $placa,
                'cedula' => (string) $numero,
                'nombre_completo' => "{$categoria} ayer",
                'cargo' => $cargo,
                'valor_var' => 9999,
            ]);
            $numero++;
        }

        $this->assertDatabaseCount('compensaciones_variables_diarias', 33);
        $this->assertDatabaseCount('modulacion_items', 33);

        $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.compensacion-variable-diaria.index', [
                'centro_plan' => 'UC',
                'fecha_desde' => $hoy,
                'fecha_hasta' => $hoy,
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('data.total', 30)
                ->where('indicadores_por_cargo.conductores', function ($rows) {
                    return count($rows) === 10
                        && (float) $rows->sum('valor') === 1000.0;
                })
                ->where('indicadores_por_cargo.responsables', function ($rows) {
                    return count($rows) === 10
                        && (float) $rows->sum('valor') === 500.0;
                })
                ->where('indicadores_por_cargo.auxiliares', function ($rows) {
                    return count($rows) === 10
                        && (float) $rows->sum('valor') === 250.0;
                })
                ->where('totales_por_dia.fechas', [$hoy])
            );
    }
}
