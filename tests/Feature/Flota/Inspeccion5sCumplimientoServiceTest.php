<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\Inspeccion5sCumplimientoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Inspeccion5sCumplimientoServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dos_conductores_planificados_tienen_calificacion_individual_por_dia(): void
    {
        $fecha = now()->subDay()->toDateString();
        $conductores = collect(['Conductor Uno', 'Conductor Dos'])->map(
            fn (string $nombre, int $index) => Colaborador::create([
                'cedula' => (string) (1000000020 + $index),
                'nombres' => $nombre,
                'apellidos' => 'Prueba',
                'cargo' => 'Conductor',
                'turno' => 'manana',
                'area' => 'Operativa',
                'is_active' => true,
            ])
        )->values();

        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'DOS123',
            'doc_tras' => 'DT-DOS123',
            'colaborador_id' => $conductores[0]->id,
            'cedula' => $conductores[0]->cedula,
            'cargo' => 'Conductor',
            'tripulacion' => [[
                'colaborador_id' => $conductores[1]->id,
                'cedula' => $conductores[1]->cedula,
                'nombres' => $conductores[1]->nombre_completo,
                'cargo' => 'Conductor',
            ]],
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'DOS123', 'is_active' => true]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $conductores[0]->id,
        ]);
        $asignacionA = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductores[0]->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ]);
        $evaluacionA = $asignacionA->evaluacion()->create([
            'estado' => 'realizada',
            'realizado_por_colaborador_id' => $conductores[0]->id,
            'fecha_realizacion' => now(),
        ]);
        $evaluacionA->evidencias()->create([
            'inspeccion_id' => $inspeccion->id,
            'archivo_path' => 'flota/inspecciones-5s/dos-conductores-a.jpg',
            'nombre_original' => 'dos-conductores-a.jpg',
        ]);
        $asignacionB = $inspeccion->asignaciones()->create([
            'colaborador_id' => $conductores[1]->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
        ]);
        $asignacionB->evaluacion()->create(['estado' => 'pendiente']);

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            $conductores->map(fn (Colaborador $conductor) => [
                'id' => $conductor->id,
                'cedula' => $conductor->cedula,
            ])->all(),
            Carbon::parse($fecha)->month,
            Carbon::parse($fecha)->year,
            'UC'
        );

        $this->assertSame(1, $resultado[$conductores[0]->id]['dias_cumplidos']);
        $this->assertSame(1, $resultado[$conductores[1]->id]['dias_incumplidos']);
    }

    public function test_cargo_explicito_de_planeacion_excluye_auxiliar_con_cargo_desactualizado(): void
    {
        $fecha = now()->subDay()->toDateString();
        $conductor = Colaborador::create([
            'cedula' => '1000000031',
            'nombres' => 'Conductor Planeado',
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        $auxiliar = Colaborador::create([
            'cedula' => '1000000032',
            'nombres' => 'Auxiliar Planeado',
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ROL123',
            'doc_tras' => 'DT-ROL123',
            'colaborador_id' => $conductor->id,
            'cedula' => $conductor->cedula,
            'cargo' => 'Conductor',
            'tripulacion' => [[
                'colaborador_id' => $auxiliar->id,
                'cedula' => $auxiliar->cedula,
                'cargo' => 'Auxiliar',
            ]],
        ]);

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            [
                ['id' => $conductor->id, 'cedula' => $conductor->cedula],
                ['id' => $auxiliar->id, 'cedula' => $auxiliar->cedula],
            ],
            Carbon::parse($fecha)->month,
            Carbon::parse($fecha)->year,
            'UC'
        );

        $this->assertSame(1, $resultado[$conductor->id]['dias_evaluables']);
        $this->assertSame(0, $resultado[$auxiliar->id]['dias_evaluables']);
    }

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

    public function test_el_cargo_de_planeacion_mantiene_5s_evaluable_sin_evento_de_tripulacion(): void
    {
        $fecha = now()->subDay()->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '1000000005',
            'nombres' => 'Sin Evento',
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'SIN-EVENTO',
            'doc_tras' => 'DT-789',
            'colaborador_id' => $colaborador->id,
            'cedula' => $colaborador->cedula,
            'cargo' => 'Conductor',
        ]);

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            [['id' => $colaborador->id, 'cedula' => $colaborador->cedula]],
            Carbon::parse($fecha)->month,
            Carbon::parse($fecha)->year,
            'UC'
        );

        $this->assertSame(1, $resultado[$colaborador->id]['dias_evaluables']);
        $this->assertSame(0, $resultado[$colaborador->id]['dias_cumplidos']);
        $this->assertSame(1, $resultado[$colaborador->id]['dias_incumplidos']);
        $this->assertSame(0.0, $resultado[$colaborador->id]['porcentaje']);
    }

    public function test_inspeccion_solo_califica_al_colaborador_que_diligencio_el_formulario(): void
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
            'doc_tras' => 'DT-123',
            'colaborador_id' => $colaboradores[0]->id,
            'cedula' => $colaboradores[0]->cedula,
            'tripulacion' => $colaboradores->slice(1)->map(fn (Colaborador $colaborador) => [
                'colaborador_id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
            ])->values()->all(),
        ]);
        EventosTripulacion::create([
            'fecha' => $fecha,
            'placa' => 'ABC123',
            'centro' => 'UC',
            'documento' => $colaboradores[1]->cedula,
            'nombre' => $colaboradores[1]->nombre_completo,
            'cargo' => 'Conductor',
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'ABC123', 'is_active' => true]);

        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $colaboradores[0]->id,
        ]);
        $fechaRescate = now()->subHours(2);
        $asignacionOriginal = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colaboradores[0]->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
            'reemplazado_en' => $fechaRescate,
        ]);
        $asignacionOriginal->evaluacion()->create(['estado' => 'pendiente']);
        $asignacionRescate = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colaboradores[1]->id,
            'tipo' => 'rescate',
            'asignado_en' => $fechaRescate,
        ]);
        $evaluacionRescate = $asignacionRescate->evaluacion()->create([
            'estado' => 'realizada',
            'fecha_realizacion' => now()->subHour(),
        ]);
        $evaluacionRescate->evidencias()->create([
            'inspeccion_id' => $inspeccion->id,
            'archivo_path' => 'flota/inspecciones-5s/prueba.jpg',
            'nombre_original' => 'prueba.jpg',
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

        $diligenciante = $colaboradores[1];

        $this->assertSame(1, $resultado[$diligenciante->id]['dias_evaluables']);
        $this->assertSame(1, $resultado[$diligenciante->id]['dias_cumplidos']);
        $this->assertSame(0, $resultado[$diligenciante->id]['dias_incumplidos']);
        $this->assertSame(100.0, $resultado[$diligenciante->id]['porcentaje']);

        $this->assertSame(0, $resultado[$colaboradores[0]->id]['dias_evaluables']);
        $this->assertSame(0, $resultado[$colaboradores[2]->id]['dias_evaluables']);
    }

    public function test_un_conductor_rescatista_recibe_un_incumplimiento_si_no_presenta_evidencia(): void
    {
        $fecha = now()->subDay()->toDateString();
        $colaboradores = collect([
            ['cedula' => '1000000011', 'nombres' => 'Original'],
            ['cedula' => '1000000012', 'nombres' => 'Rescate'],
        ])->map(fn (array $datos) => Colaborador::create([
            ...$datos,
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]));
        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'XYZ789',
            'doc_tras' => 'DT-456',
            'colaborador_id' => $colaboradores[0]->id,
            'cedula' => $colaboradores[0]->cedula,
        ]);
        EventosTripulacion::create([
            'fecha' => $fecha,
            'placa' => 'XYZ789',
            'centro' => 'UC',
            'documento' => $colaboradores[1]->cedula,
            'nombre' => $colaboradores[1]->nombre_completo,
            'cargo' => 'Conductor',
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'XYZ789', 'is_active' => true]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $colaboradores[0]->id,
        ]);
        $asignacionOriginal = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colaboradores[0]->id,
            'tipo' => 'original',
            'asignado_en' => now()->subDay(),
            'reemplazado_en' => now()->subHours(2),
        ]);
        $asignacionOriginal->evaluacion()->create(['estado' => 'pendiente']);
        $asignacionRescate = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colaboradores[1]->id,
            'tipo' => 'rescate',
            'asignado_en' => now()->subHours(2),
        ]);
        $asignacionRescate->evaluacion()->create(['estado' => 'pendiente']);

        $resultado = app(Inspeccion5sCumplimientoService::class)->calcularPorPeriodo(
            $colaboradores->map(fn (Colaborador $colaborador) => [
                'id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
            ])->all(),
            Carbon::parse($fecha)->month,
            Carbon::parse($fecha)->year,
            'UC'
        );

        $this->assertSame(0, $resultado[$colaboradores[0]->id]['dias_evaluables']);
        $this->assertSame(1, $resultado[$colaboradores[1]->id]['dias_evaluables']);
        $this->assertSame(0, $resultado[$colaboradores[1]->id]['dias_cumplidos']);
        $this->assertSame(1, $resultado[$colaboradores[1]->id]['dias_incumplidos']);
    }
}
