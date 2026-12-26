<?php

namespace Tests\Feature\Colaborador;

use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Models\Seguridad\PlanAccionOwd;
use App\Models\User;
use App\Models\UserSubmoduleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EvaluacionOwdPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /**
     * @return array{0: User, 1: Colaborador}
     */
    private function colaboradorUser(): array
    {
        Role::findOrCreate('Colaborador', 'web');
        $user = User::factory()->create();
        $user->assignRole('Colaborador');
        $colaborador = Colaborador::create([
            'user_id' => $user->id,
            'cedula' => '1002003004',
            'nombres' => 'Laura',
            'apellidos' => 'Portal',
            'codigo_qr_skap' => 'QR-LAURA',
            'estado_registro' => 'completo',
            'is_active' => true,
        ]);

        return [$user, $colaborador];
    }

    public function test_colaborador_consulta_solo_sus_preguntas_y_datos_del_plan_de_accion(): void
    {
        [$user, $colaborador] = $this->colaboradorUser();
        $otroColaborador = Colaborador::create([
            'cedula' => '2003004005',
            'nombres' => 'Mario',
            'apellidos' => 'Ejemplo',
            'codigo_qr_skap' => 'QR-MARIO',
            'estado_registro' => 'completo',
            'is_active' => true,
        ]);

        $evaluacionPropia = EvaluacionOwd::create([
            'colaborador_id' => $colaborador->id,
            'qr_safety' => 'QR-LAURA',
            'fecha_evaluacion' => '2026-12-10 10:30:00',
        ]);
        $preguntaPropia = EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacionPropia->id,
            'proceso' => 'Seguridad',
            'actividad' => 'Inspección',
            'tarea' => 'Uso de EPP',
            'puntuacion' => 'No OK',
            'requiere_plan_accion' => true,
        ]);
        PlanAccionOwd::create([
            'evaluacion_owd_pregunta_id' => $preguntaPropia->id,
            'estado' => PlanAccionOwd::ESTADO_EN_PROGRESO,
            'fecha_vencimiento' => '2026-12-31',
            'observaciones' => 'Reforzar el uso correcto del equipo.',
        ]);

        $evaluacionAjena = EvaluacionOwd::create([
            'colaborador_id' => $otroColaborador->id,
            'qr_safety' => 'QR-MARIO',
            'fecha_evaluacion' => '2026-12-11 08:15:00',
        ]);
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacionAjena->id,
            'proceso' => 'Privado',
            'actividad' => 'Privada',
            'tarea' => 'No debe mostrarse',
            'puntuacion' => 'OK',
        ]);

        $this->actingAs($user)
            ->get(route('portal.mis-evaluaciones-owd', ['colaborador' => $otroColaborador->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('colaborador/mis-evaluaciones-owd/index')
                ->where('colaborador.id', $colaborador->id)
                ->where('preguntas.total', 1)
                ->where('preguntas.data.0.qr', 'QR-LAURA')
                ->where('preguntas.data.0.proceso', 'Seguridad')
                ->where('preguntas.data.0.actividad', 'Inspección')
                ->where('preguntas.data.0.tarea', 'Uso de EPP')
                ->where('preguntas.data.0.puntuacion', 'No OK')
                ->where('preguntas.data.0.requiere_plan_accion', true)
                ->where('preguntas.data.0.plan_accion.estado', PlanAccionOwd::ESTADO_EN_PROGRESO)
                ->where('preguntas.data.0.plan_accion.observaciones', 'Reforzar el uso correcto del equipo.')
                ->where('preguntas.data', fn ($rows) => collect($rows)->pluck('tarea')->all() === ['Uso de EPP'])
            );
    }

    public function test_cuenta_sin_colaborador_vinculado_no_puede_ver_mis_evaluaciones_owd(): void
    {
        Role::findOrCreate('Colaborador', 'web');
        $user = User::factory()->create();
        $user->assignRole('Colaborador');

        $this->actingAs($user)
            ->get(route('portal.mis-evaluaciones-owd'))
            ->assertForbidden();
    }

    public function test_personalizacion_controla_el_acceso_a_mis_evaluaciones_owd(): void
    {
        [$user] = $this->colaboradorUser();
        $user->update(['modulos_personalizados' => true]);

        $this->actingAs($user)
            ->get(route('portal.mis-evaluaciones-owd'))
            ->assertForbidden();

        UserSubmoduleAccess::create([
            'user_id' => $user->id,
            'module_slug' => 'seguridad',
            'submodule_key' => 'mis-evaluaciones-owd',
        ]);

        $this->actingAs($user)
            ->get(route('portal.mis-evaluaciones-owd'))
            ->assertOk();
    }
}
