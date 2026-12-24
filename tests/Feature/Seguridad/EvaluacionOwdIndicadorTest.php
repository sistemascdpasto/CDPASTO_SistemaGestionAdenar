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

    /**
     * Regresión: el listado de indicadores carga el cumplimiento de cada
     * colaborador con `EvaluacionOwdCumplimientoService::calcular()`, que
     * hace un eager-load restringido de columnas sobre `evaluacionOwd`
     * (`->with('evaluacionOwd:id,colaborador_id,fecha_evaluacion,pillar')`)
     * — si esa lista de columnas incluyera alguna que solo existe en
     * `evaluacion_owd_preguntas` (como pasó con "proceso"), la consulta
     * revienta en MySQL en cuanto hay al menos una evaluación que cargar.
     */
    public function test_indicadores_carga_sin_error_con_evaluaciones_registradas(): void
    {
        $user = $this->seguridadUser();

        $colaborador = Colaborador::create([
            'cedula' => '900999888', 'nombres' => 'Marta', 'apellidos' => 'Lopez', 'estado_registro' => 'completo',
            'codigo_qr_skap' => 'EVALUADO9',
        ]);

        $evaluacion = EvaluacionOwd::create([
            'qr_safety' => 'EVALUADO9',
            'colaborador_id' => $colaborador->id,
            'fecha_evaluacion' => now(),
            'pillar' => 'WAREHOUSE',
        ]);

        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'proceso' => 'Abastecimiento',
            'tarea' => 'Uso de EPP',
            'puntuacion' => 'OK',
        ]);

        $this->actingAs($user)->get(route('seguridad.evaluaciones-owd.indicadores'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('seguridad/evaluaciones-owd/indicadores')
                ->has('colaboradoresCumplimiento.data', 1)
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
                ->where('cumplimientoPorPillar.0.grupo', 'WAREHOUSE')
                ->where('cumplimientoPorPillar.0.total', 1)
                ->where('cumplimientoPorPillar.0.porcentaje', 100)
                ->where('cumplimientoPorProceso.0.grupo', 'Abastecimiento')
                ->where('cumplimientoPorProceso.0.porcentaje', 100)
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
