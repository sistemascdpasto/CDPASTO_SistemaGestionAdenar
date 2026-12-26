<?php

namespace Tests\Feature\Seguridad;

use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EvaluacionOwdIndicadorTest extends TestCase
{
    use RefreshDatabase;

    private function seguridadUser(): User
    {
        $role = Role::create(['name' => 'Seguridad', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_lista_agrupa_por_evaluador_y_evaluado_en_el_mes(): void
    {
        $user = $this->seguridadUser();
        $crearColaborador = fn (string $cedula, string $nombre, string $qr) => Colaborador::create([
            'cedula' => $cedula,
            'nombres' => $nombre,
            'apellidos' => 'Prueba',
            'estado_registro' => 'completo',
            'codigo_qr_skap' => $qr,
        ]);
        $evaluador = $crearColaborador('900000001', 'Evaluador Uno', 'EVAL-UNO');
        $otroEvaluador = $crearColaborador('900000002', 'Evaluador Dos', 'EVAL-DOS');
        $evaluado = $crearColaborador('900000003', 'Evaluado Uno', 'EVDO-UNO');
        $otroEvaluado = $crearColaborador('900000004', 'Evaluado Dos', 'EVDO-DOS');

        $crearEvaluacion = function (Colaborador $quienEvalua, Colaborador $quienEsEvaluado, int $dia): void {
            $evaluacion = EvaluacionOwd::create([
                'evaluador_colaborador_id' => $quienEvalua->id,
                'evaluador' => $quienEvalua->nombres.' '.$quienEvalua->apellidos,
                'qr_safety_evaluador' => $quienEvalua->codigo_qr_skap,
                'colaborador_id' => $quienEsEvaluado->id,
                'evaluado' => $quienEsEvaluado->nombres.' '.$quienEsEvaluado->apellidos,
                'qr_safety' => $quienEsEvaluado->codigo_qr_skap,
                'fecha_evaluacion' => now()->startOfMonth()->addDays($dia)->setTime(9, 0),
                'pillar' => 'WAREHOUSE',
            ]);

            EvaluacionOwdPregunta::create([
                'evaluacion_owd_id' => $evaluacion->id,
                'proceso' => 'Abastecimiento',
                'tarea' => 'Uso de EPP',
                'puntuacion' => 'OK',
            ]);
        };

        $crearEvaluacion($evaluador, $evaluado, 1);
        $crearEvaluacion($evaluador, $evaluado, 4);
        $crearEvaluacion($otroEvaluador, $evaluado, 3);
        $crearEvaluacion($evaluador, $otroEvaluado, 2);

        $this->actingAs($user)
            ->get(route('seguridad.evaluaciones-owd.index', [
                'fecha_desde' => now()->startOfMonth()->toDateString(),
                'fecha_hasta' => now()->endOfMonth()->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('seguridad/evaluaciones-owd/index')
                ->has('grupos.data', 3)
                ->where('grupos.data.0.evaluaciones_count', 2)
                ->has('grupos.data.0.evaluaciones', 2)
            );
    }

    public function test_vista_principal_muestra_cumplimiento_por_pilar_y_proceso(): void
    {
        $user = $this->seguridadUser();

        $evaluacion = EvaluacionOwd::create([
            'qr_safety' => 'EVALUADO10',
            'fecha_evaluacion' => now(),
            'pillar' => 'WAREHOUSE',
            'agencia' => 'PASTO',
        ]);

        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'proceso' => 'Abastecimiento',
            'tarea' => 'Uso de EPP',
            'puntuacion' => 'OK',
        ]);

        $this->actingAs($user)->get(route('seguridad.evaluaciones-owd.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('seguridad/evaluaciones-owd/index')
                ->where('filters.fecha_desde', now()->startOfMonth()->toDateString())
                ->where('filters.fecha_hasta', now()->endOfMonth()->toDateString())
                ->where('cumplimientoPorPillar.0.grupo', 'WAREHOUSE')
                ->where('cumplimientoPorPillar.0.total', 1)
                ->where('cumplimientoPorPillar.0.porcentaje', 100)
                ->where('cumplimientoPorProceso.0.grupo', 'Abastecimiento')
                ->where('cumplimientoPorProceso.0.porcentaje', 100)
            );
    }

    public function test_rango_de_fechas_filtra_el_listado_y_los_indicadores(): void
    {
        $user = $this->seguridadUser();
        $fechaDesde = now()->startOfMonth()->addDays(1);
        $fechaHasta = $fechaDesde->copy()->addDays(2);
        $crearEvaluacion = function ($fecha, string $pillar, string $proceso, string $tarea, string $puntuacion): void {
            $evaluacion = EvaluacionOwd::create([
                'evaluador' => 'Evaluador Uno',
                'qr_safety_evaluador' => 'EVAL-UNO',
                'evaluado' => 'Evaluado Uno',
                'qr_safety' => 'EVDO-UNO',
                'fecha_evaluacion' => $fecha,
                'pillar' => $pillar,
            ]);

            EvaluacionOwdPregunta::create([
                'evaluacion_owd_id' => $evaluacion->id,
                'proceso' => $proceso,
                'tarea' => $tarea,
                'puntuacion' => $puntuacion,
            ]);
        };

        $crearEvaluacion($fechaDesde->copy()->setTime(8, 0), 'Dentro', 'Proceso dentro', 'Tarea dentro', 'No OK');
        $crearEvaluacion($fechaHasta->copy()->setTime(20, 0), 'Dentro', 'Proceso dentro', 'Tarea OK', 'OK');
        $crearEvaluacion($fechaHasta->copy()->addDay()->setTime(9, 0), 'Fuera', 'Proceso fuera', 'Tarea fuera', 'No OK');

        $this->actingAs($user)
            ->get(route('seguridad.evaluaciones-owd.index', [
                'fecha_desde' => $fechaDesde->toDateString(),
                'fecha_hasta' => $fechaHasta->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.fecha_desde', $fechaDesde->toDateString())
                ->where('filters.fecha_hasta', $fechaHasta->toDateString())
                ->where('grupos.total', 1)
                ->where('grupos.data.0.evaluaciones_count', 2)
                ->where('cumplimientoPorPillar.0.grupo', 'Dentro')
                ->where('cumplimientoPorPillar.0.total', 2)
                ->where('cumplimientoPorPillar.0.porcentaje', 50)
                ->where('cumplimientoPorProceso.0.grupo', 'Proceso dentro')
                ->where('cumplimientoPorProceso.0.total', 2)
                ->has('tareasMasIncumplidas', 1)
                ->where('tareasMasIncumplidas.0.grupo', 'Tarea dentro')
                ->where('tareasMasIncumplidas.0.total', 1)
            );
    }

    public function test_indicador_tareas_muestra_las_tareas_con_mas_incumplimientos(): void
    {
        $user = $this->seguridadUser();
        $evaluacion = EvaluacionOwd::create([
            'qr_safety' => 'EVALUADO11',
            'fecha_evaluacion' => now(),
            'pillar' => 'WAREHOUSE',
        ]);

        foreach (['No OK', 'No OK', 'OK', 'Not Applicable'] as $puntuacion) {
            EvaluacionOwdPregunta::create([
                'evaluacion_owd_id' => $evaluacion->id,
                'proceso' => 'Abastecimiento',
                'tarea' => 'Uso de EPP',
                'puntuacion' => $puntuacion,
            ]);
        }

        $this->actingAs($user)->get(route('seguridad.evaluaciones-owd.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('seguridad/evaluaciones-owd/index')
                ->where('tareasMasIncumplidas.0.grupo', 'Uso de EPP')
                ->where('tareasMasIncumplidas.0.total', 2)
            );
    }

    public function test_historial_json_por_colaborador_devuelve_sus_preguntas_del_periodo(): void
    {
        $user = $this->seguridadUser();
        $colaborador = Colaborador::create([
            'cedula' => '900999887',
            'nombres' => 'Ana',
            'apellidos' => 'Perez',
            'estado_registro' => 'completo',
            'codigo_qr_skap' => 'EVALUADO11',
        ]);
        $evaluacion = EvaluacionOwd::create([
            'qr_safety' => 'EVALUADO11',
            'colaborador_id' => $colaborador->id,
            'fecha_evaluacion' => now(),
            'pillar' => 'WAREHOUSE',
            'agencia' => 'PASTO',
        ]);
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'proceso' => 'Abastecimiento',
            'tarea' => 'Uso de EPP',
            'puntuacion' => 'No OK',
        ]);

        $this->actingAs($user)
            ->getJson(route('seguridad.evaluaciones-owd.cumplimiento.historial', [
                'colaborador' => $colaborador->id,
                'mes' => now()->month,
                'anio' => now()->year,
            ]))
            ->assertOk()
            ->assertJsonPath('historial.data.0.tarea', 'Uso de EPP')
            ->assertJsonPath('historial.data.0.proceso', 'Abastecimiento')
            ->assertJsonPath('historial.data.0.evaluacion_owd.pillar', 'WAREHOUSE');
    }
}
