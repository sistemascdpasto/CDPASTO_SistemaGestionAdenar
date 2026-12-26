<?php

namespace Tests\Feature\Gente;

use App\Models\Flota\Vehiculo;
use App\Models\Seguridad\Colaborador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlanPremiacionHistoricalDataCleanupMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_plan_premiacion_source_data_before_october_2026_and_keeps_october_data(): void
    {
        $colaborador = Colaborador::create([
            'cedula' => '20000011',
            'nombres' => 'Historial',
            'apellidos' => 'Premiacion',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $vehiculoAnterior = Vehiculo::create(['placa' => 'ANT-001', 'centro' => 'UC']);
        $vehiculoVigente = Vehiculo::create(['placa' => 'OCT-001', 'centro' => 'UC']);
        $timestamps = ['created_at' => now(), 'updated_at' => now()];

        $modulacionAnterior = DB::table('modulaciones')->insertGetId([
            'fecha' => '2026-09-30',
            'centro' => 'UC',
            ...$timestamps,
        ]);
        $modulacionVigente = DB::table('modulaciones')->insertGetId([
            'fecha' => '2026-10-01',
            'centro' => 'UC',
            ...$timestamps,
        ]);
        $itemAnterior = DB::table('modulacion_items')->insertGetId([
            'modulacion_id' => $modulacionAnterior,
            'placa' => 'ANT-001',
            ...$timestamps,
        ]);
        $itemVigente = DB::table('modulacion_items')->insertGetId([
            'modulacion_id' => $modulacionVigente,
            'placa' => 'OCT-001',
            ...$timestamps,
        ]);

        DB::table('sac')->insert([
            'anio' => '2026',
            'mes' => '9',
            'fecha' => '2026-09-30',
            'modulacion_id' => $modulacionAnterior,
            ...$timestamps,
        ]);
        DB::table('sac')->insert([
            'anio' => '2026',
            'mes' => '10',
            'fecha' => '2026-10-01',
            'modulacion_id' => $modulacionVigente,
            ...$timestamps,
        ]);

        DB::table('vehiculo_inspecciones_5s')->insert([
            [
                'modulacion_id' => $modulacionAnterior,
                'modulacion_item_id' => $itemAnterior,
                'vehiculo_id' => $vehiculoAnterior->id,
                'fecha' => '2026-09-30',
                'centro' => 'UC',
                ...$timestamps,
            ],
            [
                'modulacion_id' => $modulacionVigente,
                'modulacion_item_id' => $itemVigente,
                'vehiculo_id' => $vehiculoVigente->id,
                'fecha' => '2026-10-01',
                'centro' => 'UC',
                ...$timestamps,
            ],
        ]);

        DB::table('acis')->insert([
            ['folio' => 'ACI-ANTERIOR', 'fecha_incidente' => '2026-09-30', ...$timestamps],
            ['folio' => 'ACI-OCTUBRE', 'fecha_incidente' => '2026-10-01', ...$timestamps],
        ]);
        DB::table('evaluaciones_owd')->insert([
            ['fecha_evaluacion' => '2026-09-30', ...$timestamps],
            ['fecha_evaluacion' => '2026-10-01', ...$timestamps],
        ]);
        DB::table('geovictoria_asistencias')->insert([
            ['identificador' => 'ANT-001', 'fecha' => '2026-09-30', ...$timestamps],
            ['identificador' => 'OCT-001', 'fecha' => '2026-10-01', ...$timestamps],
        ]);
        DB::table('eventos_tripulacion')->insert([
            ['fecha' => '2026-09-30', 'placa' => 'ANT-001', 'nombre' => 'Anterior', ...$timestamps],
            ['fecha' => '2026-10-01', 'placa' => 'OCT-001', 'nombre' => 'Octubre', ...$timestamps],
        ]);
        DB::table('colaborador_calificaciones')->insert([
            [
                'identificacion' => $colaborador->cedula,
                'modulo' => 'Anterior',
                'mes' => 9,
                'anio' => 2026,
                ...$timestamps,
            ],
            [
                'identificacion' => $colaborador->cedula,
                'modulo' => 'Octubre',
                'mes' => 10,
                'anio' => 2026,
                ...$timestamps,
            ],
        ]);
        DB::table('checklist_plan_premiacion')->insert([
            ['colaborador_id' => $colaborador->id, 'mes' => 9, 'anio' => 2026, ...$timestamps],
            ['colaborador_id' => $colaborador->id, 'mes' => 10, 'anio' => 2026, ...$timestamps],
        ]);
        DB::table('plan_premiacion_gente_configuraciones')->insert([
            ['centro' => 'UC', 'mes' => 9, 'anio' => 2026, 'modo_gente' => 'manual', ...$timestamps],
            ['centro' => 'UC', 'mes' => 10, 'anio' => 2026, 'modo_gente' => 'manual', ...$timestamps],
        ]);

        $migration = require database_path(
            'migrations/2026_12_26_093358_delete_plan_premiacion_data_before_october_2026.php'
        );
        $migration->up();

        $this->assertDatabaseMissing('modulaciones', ['id' => $modulacionAnterior]);
        $this->assertDatabaseMissing('modulacion_items', ['id' => $itemAnterior]);
        $this->assertDatabaseHas('modulaciones', ['id' => $modulacionVigente]);
        $this->assertDatabaseHas('modulacion_items', ['id' => $itemVigente]);
        $this->assertDatabaseCount('sac', 1);
        $this->assertDatabaseCount('vehiculo_inspecciones_5s', 1);

        foreach ([
            'acis' => ['fecha_incidente' => '2026-09-30'],
            'evaluaciones_owd' => ['fecha_evaluacion' => '2026-09-30'],
            'geovictoria_asistencias' => ['fecha' => '2026-09-30'],
            'eventos_tripulacion' => ['fecha' => '2026-09-30'],
            'colaborador_calificaciones' => ['mes' => 9, 'anio' => 2026],
            'checklist_plan_premiacion' => ['mes' => 9, 'anio' => 2026],
            'plan_premiacion_gente_configuraciones' => ['mes' => 9, 'anio' => 2026],
        ] as $table => $where) {
            $this->assertDatabaseMissing($table, $where);
        }

        $this->assertDatabaseHas('acis', ['folio' => 'ACI-OCTUBRE']);
        $this->assertDatabaseHas('evaluaciones_owd', ['fecha_evaluacion' => '2026-10-01']);
        $this->assertDatabaseHas('geovictoria_asistencias', ['identificador' => 'OCT-001']);
        $this->assertDatabaseHas('eventos_tripulacion', ['placa' => 'OCT-001']);
        $this->assertDatabaseHas('colaborador_calificaciones', ['modulo' => 'Octubre']);
        $this->assertDatabaseHas('checklist_plan_premiacion', ['mes' => 10, 'anio' => 2026]);
        $this->assertDatabaseHas('plan_premiacion_gente_configuraciones', ['mes' => 10, 'anio' => 2026]);
    }
}
