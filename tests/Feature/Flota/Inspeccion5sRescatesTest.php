<?php

namespace Tests\Feature\Flota;

use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sCriterio;
use App\Models\Flota\VehiculoInspeccion5sEvidencia;
use App\Models\Flota\VehiculoInspeccion5sRespuesta;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Inspeccion5sRescatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_consolidates_duplicate_parents_without_losing_individual_evidence(): void
    {
        $original = $this->crearConductor('1000000201', 'Original');
        $rescuer = $this->crearConductor('1000000202', 'Rescate');
        $fecha = now()->subDay()->toDateString();
        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'BCK123',
            'doc_tras' => 'DT-BCK123',
            'colaborador_id' => $original->id,
            'cedula' => $original->cedula,
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'BCK123', 'is_active' => true]);
        Schema::table('vehiculo_inspecciones_5s', function (Blueprint $table): void {
            $table->dropUnique('inspeccion_5s_item_unique');
        });
        $inspeccionOriginal = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $original->id,
        ]);
        $inspeccionRescate = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $rescuer->id,
        ]);
        $criterioId = (int) VehiculoInspeccion5sCriterio::query()->where('orden', 1)->value('id');
        foreach ([$inspeccionOriginal, $inspeccionRescate] as $inspection) {
            VehiculoInspeccion5sRespuesta::create([
                'inspeccion_id' => $inspection->id,
                'criterio_id' => $criterioId,
                'resultado' => true,
            ]);
        }
        VehiculoInspeccion5sEvidencia::create([
            'inspeccion_id' => $inspeccionRescate->id,
            'archivo_path' => 'flota/inspecciones-5s/backfill.jpg',
            'nombre_original' => 'backfill.jpg',
        ]);

        $backfill = require database_path(
            'migrations/2026_12_21_143210_backfill_vehiculo_inspeccion_5s_assignments_and_evaluations.php'
        );
        $backfill->up();
        $backfill->up();

        $evaluacionesPorColaborador = DB::table('vehiculo_inspeccion_5s_asignaciones as asignaciones')
            ->join('vehiculo_inspeccion_5s_evaluaciones as evaluaciones', 'evaluaciones.asignacion_id', '=', 'asignaciones.id')
            ->where('asignaciones.inspeccion_id', $inspeccionOriginal->id)
            ->pluck('evaluaciones.id', 'asignaciones.colaborador_id');
        $evaluacionOriginalId = (int) $evaluacionesPorColaborador[$original->id];
        $evaluacionRescateId = (int) $evaluacionesPorColaborador[$rescuer->id];

        $this->assertDatabaseCount('vehiculo_inspecciones_5s', 1);
        $this->assertDatabaseCount('vehiculo_inspeccion_5s_asignaciones', 2);
        $this->assertDatabaseCount('vehiculo_inspeccion_5s_respuestas', 2);
        $this->assertNotSame($evaluacionOriginalId, $evaluacionRescateId);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'evaluacion_id' => $evaluacionOriginalId,
            'resultado' => true,
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_respuestas', [
            'evaluacion_id' => $evaluacionRescateId,
            'resultado' => true,
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_evidencias', [
            'inspeccion_id' => $inspeccionOriginal->id,
            'evaluacion_id' => $evaluacionRescateId,
            'archivo_path' => 'flota/inspecciones-5s/backfill.jpg',
        ]);
    }

    public function test_backfill_does_not_infer_a_rescue_from_ambiguous_crew_history(): void
    {
        $original = $this->crearConductor('1000000301', 'Original');
        $tripulante = $this->crearConductor('1000000302', 'Tripulante');
        $fecha = now()->subDay()->toDateString();
        $modulacion = Modulacion::create(['fecha' => $fecha, 'centro' => 'UC']);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'TRP123',
            'doc_tras' => 'DT-TRP123',
            'colaborador_id' => $original->id,
            'cedula' => $original->cedula,
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'TRP123', 'is_active' => true]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => $fecha,
            'centro' => 'UC',
            'colaborador_id' => $original->id,
        ]);
        $inspeccion->tripulantes()->create(['colaborador_id' => $tripulante->id]);

        $backfill = require database_path(
            'migrations/2026_12_21_143210_backfill_vehiculo_inspeccion_5s_assignments_and_evaluations.php'
        );
        $backfill->up();

        $this->assertDatabaseCount('vehiculo_inspeccion_5s_asignaciones', 1);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_asignaciones', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $original->id,
            'tipo' => 'original',
        ]);
        $this->assertDatabaseHas('vehiculo_inspeccion_5s_tripulantes', [
            'inspeccion_id' => $inspeccion->id,
            'colaborador_id' => $tripulante->id,
        ]);
    }

    private function crearConductor(string $cedula, string $nombre): Colaborador
    {
        return Colaborador::create([
            'cedula' => $cedula,
            'nombres' => $nombre,
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'turno' => 'manana',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
    }

}
