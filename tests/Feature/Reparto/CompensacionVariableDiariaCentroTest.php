<?php

namespace Tests\Feature\Reparto;

use App\Models\Gente\Cargo;
use App\Models\Reparto\CompensacionVariableDiaria;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use App\Services\Reparto\CompensacionVariableDiariaImportService;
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

    private function crearRegistro(string $placa, string $cedula, string $nombre, ?string $centro = 'UC'): void
    {
        $fecha = now()->toDateString();

        CompensacionVariableDiaria::create([
            'fecha' => $fecha,
            'centro' => $centro,
            'anio' => (int) now()->format('Y'),
            'mes' => now()->locale('es')->monthName,
            'placa' => $placa,
            'cedula' => $cedula,
            'nombre_completo' => $nombre,
            'cargo' => 'CONDUCTOR',
        ]);
    }

    private function crearColaborador(string $cedula, string $area = 'Operativa', string $cargo = 'CONDUCTOR'): void
    {
        Colaborador::create([
            'cedula' => $cedula,
            'nombres' => "Colaborador {$cedula}",
            'apellidos' => 'Prueba',
            'cargo' => $cargo,
            'area' => $area,
            'is_active' => true,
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
        $this->crearColaborador('10001');
        $this->crearColaborador('10002');
        $this->crearColaborador('20002');
        $this->crearColaborador('30003', 'Administrativa', 'SECRETARIA');

        $this->crearRegistro('UC100', '10001', 'Maria Solano', 'UC');
        $this->crearRegistro('UC101', '10002', 'Zora Alvarez', 'UC');
        $this->crearRegistro('UD200', '20002', 'Juan Perez', 'UD');
        $this->crearRegistro('CO999', '30003', 'Registro sin planeacion', null);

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
        $this->crearColaborador('40004', 'Administrativa', 'SECRETARIA');
        $this->crearRegistro('UC102', '40004', 'Colaborador Administrativo', 'UC');
        $this->crearPlaneacion('UC', 'UC102');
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
                $this->crearColaborador((string) $numero, 'Operativa', $cargo);
                ModulacionItem::create([
                    'modulacion_id' => $modulacionHoy->id,
                    'placa' => $placa,
                ]);
                CompensacionVariableDiaria::create([
                    'fecha' => $hoy,
                    'centro' => 'UC',
                    'placa' => $placa,
                    'cedula' => (string) $numero,
                    'nombre_completo' => "{$categoria} {$numero}",
                    'cargo' => $cargo,
                    'valor_var' => $valorVariable,
                ]);
                $numero++;
            }

            $placa = 'UC' . str_pad((string) $numero, 3, '0', STR_PAD_LEFT);
            $this->crearColaborador((string) $numero, 'Operativa', $cargo);
            ModulacionItem::create([
                'modulacion_id' => $modulacionAyer->id,
                'placa' => $placa,
            ]);
            CompensacionVariableDiaria::create([
                'fecha' => $ayer,
                'centro' => 'UC',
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

    public function test_calcula_cvd_solo_para_colaboradores_y_cargos_operativos(): void
    {
        $fecha = now()->startOfMonth()->toDateString();
        $this->crearColaborador('70001', 'Operativa', 'CONDUCTOR');
        $this->crearColaborador('70002', 'Administrativa', 'SECRETARIA');
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa', 'valor_cvd' => 260000]);
        Cargo::create(['nombre' => 'SECRETARIA', 'area' => 'Administrativa', 'valor_cvd' => 130000]);

        EventosTripulacion::create([
            'fecha' => $fecha,
            'centro' => 'UC',
            'placa' => 'OP700',
            'documento' => '70001',
            'cargo' => 'CONDUCTOR',
            'rechazos' => 1.5,
        ]);
        EventosTripulacion::create([
            'fecha' => $fecha,
            'centro' => 'UC',
            'placa' => 'AD700',
            'documento' => '70002',
            'cargo' => 'SECRETARIA',
            'rechazos' => 1.5,
        ]);
        CompensacionVariableDiaria::create([
            'fecha' => $fecha,
            'cedula' => '70002',
            'nombre_completo' => 'Colaborador 70002',
            'cargo' => 'SECRETARIA',
        ]);

        $resultado = app(CompensacionVariableDiariaImportService::class)
            ->calcularDesdeEventos((int) now()->format('Y'), (int) now()->format('n'));

        $this->assertSame(1, $resultado['total_procesados']);
        $this->assertDatabaseHas('compensaciones_variables_diarias', [
            'cedula' => '70001',
            'valor_x_dia' => 10000,
        ]);
        $this->assertDatabaseMissing('compensaciones_variables_diarias', ['cedula' => '70002']);
    }

    public function test_calcula_y_guarda_por_separado_el_centro_de_cada_evento_operativo(): void
    {
        $fecha = now()->startOfMonth()->toDateString();
        $this->crearColaborador('70003', 'Operativa', 'CONDUCTOR');
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa', 'valor_cvd' => 260000]);

        foreach ([
            ['UC', 'UC700'],
            ['UD', 'UD700'],
        ] as [$centro, $placa]) {
            EventosTripulacion::create([
                'fecha' => $fecha,
                'centro' => $centro,
                'placa' => $placa,
                'documento' => '70003',
                'cargo' => 'CONDUCTOR',
                'rechazos' => 1.5,
            ]);
        }

        $resultado = app(CompensacionVariableDiariaImportService::class)
            ->calcularDesdeEventos((int) now()->format('Y'), (int) now()->format('n'));

        $this->assertSame(2, $resultado['total_procesados']);
        $this->assertDatabaseHas('compensaciones_variables_diarias', [
            'cedula' => '70003',
            'centro' => 'UC',
            'placa' => 'UC700',
        ]);
        $this->assertDatabaseHas('compensaciones_variables_diarias', [
            'cedula' => '70003',
            'centro' => 'UD',
            'placa' => 'UD700',
        ]);
    }

    public function test_migracion_asigna_centros_y_elimina_filas_sin_area_operativa_o_sin_centro(): void
    {
        $fecha = now()->toDateString();
        $this->crearColaborador('72001', 'Operativa');
        $this->crearColaborador('72002', 'Administrativa', 'SECRETARIA');

        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UD']);
        ModulacionItem::create(['modulacion_id' => $modulacion->id, 'placa' => 'UD720']);

        EventosTripulacion::create([
            'fecha' => $fecha,
            'placa' => 'UD720',
            'documento' => '72001',
            'rechazos' => 1.5,
        ]);
        EventosTripulacion::create([
            'fecha' => $fecha,
            'placa' => 'NO-CENTER',
            'documento' => '72001',
            'rechazos' => 1.5,
        ]);
        EventosTripulacion::create([
            'fecha' => $fecha,
            'placa' => 'UD720',
            'documento' => '72002',
            'rechazos' => 1.5,
        ]);
        $this->crearRegistro('UD720', '72001', 'Operativo', null);
        $this->crearRegistro('NO-CENTER', '72001', 'Sin centro', null);
        $this->crearRegistro('UD720', '72002', 'Administrativo', null);

        $migration = require database_path('migrations/2026_11_30_135950_backfill_centers_and_remove_unassigned_calculation_rows.php');
        $migration->up();

        $this->assertDatabaseHas('eventos_tripulacion', [
            'documento' => '72001',
            'placa' => 'UD720',
            'centro' => 'UD',
        ]);
        $this->assertDatabaseMissing('eventos_tripulacion', ['placa' => 'NO-CENTER']);
        $this->assertDatabaseMissing('eventos_tripulacion', ['documento' => '72002']);
        $this->assertDatabaseHas('compensaciones_variables_diarias', [
            'cedula' => '72001',
            'placa' => 'UD720',
            'centro' => 'UD',
        ]);
        $this->assertDatabaseMissing('compensaciones_variables_diarias', ['placa' => 'NO-CENTER']);
        $this->assertDatabaseMissing('compensaciones_variables_diarias', ['cedula' => '72002']);
    }
}
