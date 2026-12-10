<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\Inspeccion5sCumplimientoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Inspeccion5sCumplimientoServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_periodo_sin_planeacion_retorna_metricas_no_evaluables_y_dias_excluidos(): void
    {
        $colaborador = Colaborador::create([
            'cedula' => '1000000004',
            'nombres' => 'Sin Planeación',
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        $periodo = now()->subDay();

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            [['id' => $colaborador->id, 'cedula' => $colaborador->cedula]],
            $periodo->month,
            $periodo->year,
            'UC'
        );

        $this->assertSame(0, $resultado[$colaborador->id]['dias_evaluables']);
        $this->assertSame(0, $resultado[$colaborador->id]['dias_cumplidos']);
        $this->assertSame(0, $resultado[$colaborador->id]['dias_incumplidos']);
        $this->assertNull($resultado[$colaborador->id]['porcentaje']);
        $this->assertSame('N/A', $resultado[$colaborador->id]['porcentaje_label']);
        $this->assertGreaterThan(0, $resultado[$colaborador->id]['dias_excluidos']);
    }

    public function test_inspeccion_diligenciada_por_un_tripulante_cuenta_para_toda_la_tripulacion(): void
    {
        $fecha = now()->subDay()->toDateString();
        $periodo = Carbon::parse($fecha);
        $colaboradores = collect([
            ['cedula' => '1000000001', 'nombres' => 'Conductor Uno'],
            ['cedula' => '1000000002', 'nombres' => 'Tripulante Dos'],
            ['cedula' => '1000000003', 'nombres' => 'Tripulante Tres'],
        ])->map(fn (array $datos) => Colaborador::create([
            ...$datos,
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]));

        $modulacion = Modulacion::create([
            'fecha' => $fecha,
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ABC123',
            'colaborador_id' => $colaboradores[0]->id,
            'cedula' => $colaboradores[0]->cedula,
            'tripulacion' => $colaboradores->slice(1)->map(fn (Colaborador $colaborador) => [
                'colaborador_id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
            ])->values()->all(),
        ]);

        VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'placa' => 'ABC123',
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_nombres' => $colaboradores[1]->nombre_completo,
        ]);

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            $colaboradores->map(fn (Colaborador $colaborador) => [
                'id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
            ])->all(),
            $periodo->month,
            $periodo->year,
            'UC'
        );

        foreach ($colaboradores as $colaborador) {
            $this->assertSame(1, $resultado[$colaborador->id]['dias_evaluables']);
            $this->assertSame(1, $resultado[$colaborador->id]['dias_cumplidos']);
            $this->assertSame(0, $resultado[$colaborador->id]['dias_incumplidos']);
            $this->assertSame(100.0, $resultado[$colaborador->id]['porcentaje']);
        }
    }
}
