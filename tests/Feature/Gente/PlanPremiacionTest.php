<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\ColaboradorCalificacion;
use App\Models\Gente\CorreccionMarcacion;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Models\User;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PlanPremiacionTest extends TestCase
{
    use RefreshDatabase;

    private function genteUser(): User
    {
        $role = Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_plan_premiacion_calcula_porcentaje_proporcional_base_32_acis(): void
    {
        $user = $this->genteUser();

        $colab100 = Colaborador::create([
            'cedula' => '11111111',
            'nombres' => 'Juan',
            'apellidos' => 'Perez',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $colab50 = Colaborador::create([
            'cedula' => '22222222',
            'nombres' => 'Maria',
            'apellidos' => 'Gomez',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $colab0 = Colaborador::create([
            'cedula' => '33333333',
            'nombres' => 'Carlos',
            'apellidos' => 'Lopez',
            'cargo' => 'Mecanico',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        // 32 ACIs para colab100 (100%)
        for ($i = 1; $i <= 32; $i++) {
            Aci::create([
                'folio' => "P100-{$i}",
                'colaborador_id' => $colab100->id,
                'fecha_incidente' => '2026-09-01',
            ]);
        }

        // 16 ACIs para colab50 (50%)
        for ($i = 1; $i <= 16; $i++) {
            Aci::create([
                'folio' => "P50-{$i}",
                'colaborador_id' => $colab50->id,
                'fecha_incidente' => '2026-09-02',
            ]);
        }

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('resumen.meta_base', 32)
            ->where('resumen.total_colaboradores', 3)
            ->where('resumen.total_acis_mes', 48)
            ->where('resumen.cumplen_meta', 1)
            ->where('resumen.en_progreso', 1)
            ->where('resumen.sin_participacion', 1)
            ->where('resumen.promedio_porcentaje', fn ($val) => (float) $val === 50.0)
            ->where('colaboradores', function ($colabs) use ($colab100, $colab50, $colab0) {
                $c = collect($colabs)->keyBy('id');

                return $c[$colab100->id]['aci_realizadas'] === 32
                    && (float) $c[$colab100->id]['porcentaje'] === 100.0
                    && $c[$colab100->id]['cumple'] === true
                    && $c[$colab100->id]['estado'] === 'meta_alcanzada'
                    && $c[$colab50->id]['aci_realizadas'] === 16
                    && (float) $c[$colab50->id]['porcentaje'] === 50.0
                    && $c[$colab50->id]['cumple'] === false
                    && $c[$colab50->id]['estado'] === 'en_progreso'
                    && $c[$colab0->id]['aci_realizadas'] === 0
                    && (float) $c[$colab0->id]['porcentaje'] === 0.0
                    && $c[$colab0->id]['cumple'] === false
                    && $c[$colab0->id]['estado'] === 'sin_participacion';
            }));
    }

    public function test_plan_premiacion_calcula_porcentaje_owd_ruta(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '44444444',
            'nombres' => 'Pedro',
            'apellidos' => 'Ramirez',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $evaluacion = EvaluacionOwd::create([
            'colaborador_id' => $colab->id,
            'fecha_evaluacion' => '2026-09-10 10:00:00',
        ]);

        // Pregunta OK (suma 100%)
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'OK',
        ]);

        // Pregunta No OK (suma 0%)
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'No OK',
        ]);

        // Pregunta Not Applicable (no suma ni disminuye)
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacion->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'Not Applicable',
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colab->id]['porcentaje_owd_ruta'] === 0.0
                    && $c[$colab->id]['porcentaje_owd_ruta_label'] === '0%';
            }));
    }

    public function test_plan_premiacion_calcula_promedio_calificaciones_modulos(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '123456',
            'nombres' => 'Juan',
            'apellidos' => 'Perez',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        // Notas: 90, 100, 80, 100 -> Promedio = 92.5%
        foreach ([90, 100, 80, 100] as $idx => $nota) {
            ColaboradorCalificacion::create([
                'identificacion' => '123456',
                'colaborador' => 'Juan Perez',
                'modulo' => "Modulo {$idx}",
                'nota_modulo' => $nota,
                'centro_distribucion' => 'UC',
            ]);
        }

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colab->id]['promedio_calificaciones'] === 92.5
                    && $c[$colab->id]['promedio_calificaciones_label'] === '92.5%';
            }));
    }

    public function test_plan_premiacion_calcula_porcentaje_dpo_academy(): void
    {
        $user = $this->genteUser();

        $colabEnDpo = Colaborador::create([
            'cedula' => '555555',
            'nombres' => 'Sponge',
            'apellidos' => 'Bob',
            'cargo' => 'Cocinero',
            'area' => 'Operativa',
            'centro' => 'UC',
            'codigo_qr_skap' => 'S0KGTNLE',
            'is_active' => true,
        ]);

        $colabFueraDpo = Colaborador::create([
            'cedula' => '666666',
            'nombres' => 'Patrick',
            'apellidos' => 'Star',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'codigo_qr_skap' => 'PATRICK123',
            'is_active' => true,
        ]);

        // Registrar $colabEnDpo en dpo_academy con el mes/año de la importación.
        // En producción la importación siempre guarda mes y anio desde el
        // selector de fecha del dialog — el test replica ese comportamiento.
        \App\Models\Gente\DpoAcademy::create([
            'colaborador_id' => $colabEnDpo->id,
            'qr_safety'      => 'S0KGTNLE',
            'nombre'         => 'Sponge Bob',
            'centro'         => 'UC',
            'mes'            => 9,
            'anio'           => 2026,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colabEnDpo, $colabFueraDpo) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colabEnDpo->id]['porcentaje_dpo'] === 0.0
                    && $c[$colabEnDpo->id]['porcentaje_dpo_label'] === '0%'
                    && (float) $c[$colabFueraDpo->id]['porcentaje_dpo'] === 100.0
                    && $c[$colabFueraDpo->id]['porcentaje_dpo_label'] === '100%';
            }));
    }

    public function test_plan_premiacion_calcula_porcentaje_ausentismo(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '777777',
            'nombres' => 'Sandy',
            'apellidos' => 'Cheeks',
            'cargo' => 'Ingeniera',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        // Sin toggle manual → ausentismo_ok = true por defecto → 100%
        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colab->id]['porcentaje_ausentismo'] === 100.0
                    && $c[$colab->id]['porcentaje_ausentismo_label'] === '100%';
            }));

        // Hacer toggle → ausentismo UD = false → 0%
        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]);

        $response2 = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response2->assertOk();
        $response2->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colab->id]['porcentaje_ausentismo'] === 0.0
                    && $c[$colab->id]['porcentaje_ausentismo_label'] === '0%';
            }));
    }

    public function test_plan_premiacion_calcula_porcentaje_malas_marcaciones(): void
    {
        $user = $this->genteUser();

        $colabEnMalas = Colaborador::create([
            'cedula' => '99887766',
            'nombres' => 'Juan',
            'apellidos' => 'Valdez',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $colabLimpio = Colaborador::create([
            'cedula' => '11223344',
            'nombres' => 'Luisa',
            'apellidos' => 'Lane',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        // Registrar $colabEnMalas en correcciones_marcaciones
        \App\Models\Gente\CorreccionMarcacion::create([
            'identificacion' => '99887766',
            'fecha' => '2026-09-02',
            'nombre_completo' => 'Juan Valdez',
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colabEnMalas, $colabLimpio) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colabEnMalas->id]['porcentaje_malas_marcaciones'] === 0.0
                    && $c[$colabEnMalas->id]['porcentaje_malas_marcaciones_label'] === '0%'
                    && (float) $c[$colabLimpio->id]['porcentaje_malas_marcaciones'] === 100.0
                    && $c[$colabLimpio->id]['porcentaje_malas_marcaciones_label'] === '100%';
            }));
    }

    public function test_plan_premiacion_calcula_porcentaje_rechazos(): void
    {
        $user = $this->genteUser();

        $colabConRechazos = Colaborador::create([
            'cedula' => '55443322',
            'nombres' => 'Mario',
            'apellidos' => 'Bros',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $colabSinRechazos = Colaborador::create([
            'cedula' => '99001122',
            'nombres' => 'Luigi',
            'apellidos' => 'Bros',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        // Registrar registros en eventos_tripulacion con rechazos 3.5 y 4.5 -> Promedio 4.0%
        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-05',
            'placa' => 'ABC123',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 3.5,
        ]);

        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-10',
            'placa' => 'ABC123',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 4.5,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colabConRechazos, $colabSinRechazos) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colabConRechazos->id]['porcentaje_rechazos'] === 4.0
                    && $c[$colabConRechazos->id]['porcentaje_rechazos_label'] === '4%'
                    && $c[$colabSinRechazos->id]['porcentaje_rechazos'] === null
                    && $c[$colabSinRechazos->id]['porcentaje_rechazos_label'] === 'N/A';
            }));
    }

    public function test_plan_premiacion_calcula_metricas_eventos_tripulacion_y_checklist_default_100(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '66778899',
            'nombres' => 'Yoshi',
            'apellidos' => 'Dino',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-12',
            'placa' => 'XYZ987',
            'documento' => '66778899',
            'nombre' => 'Yoshi Dino',
            'adherencia_tiempo' => 92.5,
            'rmd' => '4.2',
            'adherencia_checklist_pre' => 88.0,
            'adherencia_checklist_post' => 96.0,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colab->id]['porcentaje_adherencia_tiempo'] === 92.5
                    && $c[$colab->id]['porcentaje_adherencia_tiempo_label'] === '92.5%'
                    && (float) $c[$colab->id]['promedio_rmd'] === 4.2
                    && $c[$colab->id]['promedio_rmd_label'] === '4.2'
                    && (float) $c[$colab->id]['porcentaje_checklist_pre'] === 100.0
                    && $c[$colab->id]['porcentaje_checklist_pre_label'] === 'Aprobado'
                    && (float) $c[$colab->id]['porcentaje_checklist_post'] === 100.0
                    && $c[$colab->id]['porcentaje_checklist_post_label'] === 'Aprobado';
            }));
    }

    public function test_plan_premiacion_toggle_manual_checklist(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '88888888',
            'nombres' => 'Mario',
            'apellidos' => 'Speedy',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-checklist'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'pre',
            'centro' => 'UD',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'cl_pre' => false,
            'cl_post' => true,
        ]);

        // Verificar que con 1 checklist No Aprobado, resultado_flota es 0%
        $responseIndex = $this->actingAs($user)->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']));
        $responseIndex->assertOk();
        $responseIndex->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');
                return (float)$c[$colab->id]['resultado_flota'] === 0.0;
            })
        );
    }

    public function test_plan_premiacion_no_incluye_operativos_sin_centro_confirmado_ni_otras_areas(): void
    {
        $user = $this->genteUser();
        $centroUc = Colaborador::create([
            'cedula' => '88000001',
            'nombres' => 'Operativo',
            'apellidos' => 'UC',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $centroUd = Colaborador::create([
            'cedula' => '88000002',
            'nombres' => 'Operativo',
            'apellidos' => 'UD',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $centroPorPlaneacion = Colaborador::create([
            'cedula' => '88000003',
            'nombres' => 'Operativo',
            'apellidos' => 'Planeacion',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        $sinCentro = Colaborador::create([
            'cedula' => '88000004',
            'nombres' => 'Operativo',
            'apellidos' => 'Sin Centro',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'is_active' => true,
        ]);
        Colaborador::create([
            'cedula' => '88000005',
            'nombres' => 'Administrativo',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar',
            'area' => 'Administrativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $modulacion = Modulacion::create(['fecha' => '2026-09-10', 'centro' => 'UC']);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC-880',
            'colaborador_id' => $centroPorPlaneacion->id,
            'cedula' => $centroPorPlaneacion->cedula,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('resumen.total_colaboradores', 2)
                ->where('colaboradores', function ($rows) use ($centroUc, $centroPorPlaneacion, $centroUd, $sinCentro) {
                    $ids = collect($rows)->pluck('id')->all();

                    return in_array($centroUc->id, $ids, true)
                        && in_array($centroPorPlaneacion->id, $ids, true)
                        && ! in_array($centroUd->id, $ids, true)
                        && ! in_array($sinCentro->id, $ids, true);
                })
            );
    }

    public function test_plan_premiacion_no_guarda_checklist_para_no_operativos_o_sin_centro(): void
    {
        $user = $this->genteUser();
        $noOperativo = Colaborador::create([
            'cedula' => '88000011',
            'nombres' => 'Administrativo',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar',
            'area' => 'Administrativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $sinCentro = Colaborador::create([
            'cedula' => '88000012',
            'nombres' => 'Operativo',
            'apellidos' => 'Sin Centro',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        foreach ([$noOperativo, $sinCentro] as $colaborador) {
            $this->actingAs($user)
                ->post(route('gente.plan-premiacion.toggle-checklist'), [
                    'colaborador_id' => $colaborador->id,
                    'mes' => 9,
                    'anio' => 2026,
                    'tipo' => 'pre',
                    'centro' => 'UC',
                ])
                ->assertForbidden();

            $this->assertDatabaseMissing('checklist_plan_premiacion', [
                'colaborador_id' => $colaborador->id,
                'mes' => 9,
                'anio' => 2026,
            ]);
        }
    }

    public function test_plan_premiacion_calcula_resultado_promedio_aci_ows_calificaciones(): void
    {
        $user = $this->genteUser();

        $colab = Colaborador::create([
            'cedula' => '99887766',
            'nombres' => 'Mario',
            'apellidos' => 'Bros',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        // 1. Calificaciones de Módulos (100%)
        ColaboradorCalificacion::create([
            'identificacion' => '99887766',
            'modulo' => 'Modulo 1',
            'nota_modulo' => 100.0,
            'centro_distribucion' => 'UC',
        ]);

        // 2. Evaluaciones OWD Ruta (80% -> 4 OK de 5)
        $eval = \App\Models\Seguridad\EvaluacionOwd::create([
            'colaborador_id' => $colab->id,
            'fecha_evaluacion' => '2026-09-01',
        ]);
        for ($i = 0; $i < 4; $i++) {
            EvaluacionOwdPregunta::create([
                'evaluacion_owd_id' => $eval->id,
                'actividad' => 'Ruta',
                'puntuacion' => 'OK',
            ]);
        }
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $eval->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'NO OK',
        ]);

        // 3. ACI Realizadas: 28.8 ACIs para dar exactamente 90% (28.8 / 32 * 100 = 90%) -> 28.8 es (28.8) o p.ej. 28.8 ACIs
        // Con 28.8 ACIs en 32: 28.8 / 32 * 100 = 90%
        // O 28 ACIs: 28/32 = 87.5%
        // Si 28.8 -> pongamos 28.8 ACI records or 28 ACIs
        // ACI: 90% (28.8 -> 28.8) -> let's create 28 ACIs + count logic
        // If 28 ACIs -> 28/32 = 87.5%
        // Average: (87.5 + 80 + 100) / 3 = 89.2%
        // Let's create 28 ACIs:
        for ($i = 0; $i < 28; $i++) {
            Aci::create([
                'folio' => 'FOL-' . $i,
                'colaborador_id' => $colab->id,
                'fecha_incidente' => '2026-09-02',
            ]);
        }

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colab) {
                $c = collect($colabs)->keyBy('id');
                $item = $c[$colab->id];

                // ACI: 28/32 * 100 = 87.5% -> 87.5% * 10% = 8.75%
                // OWD: Tiene 1 NO OK -> 0.0% -> 0.0% * 15% = 0.0%
                // Calificaciones: 100.0% -> 100.0% * 10% = 10.0%
                // Resultado Seguridad: 8.75 + 0.0 + 10.0 = 18.75 -> 18.8%
                return (float) $item['resultado'] === 18.8
                    && $item['resultado_label'] === '18.8%'
                    && (float) $item['resultado_asistencia'] === 15.0
                    && $item['resultado_asistencia_label'] === '15%';
            })
        );
    }

    public function test_plan_premiacion_exportar_csv(): void
    {
        $user = $this->genteUser();

        Colaborador::create([
            'cedula' => '11111111',
            'nombres' => 'Juan',
            'apellidos' => 'Perez',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.exportar', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('plan_premiacion_2026_9.xlsx', $response->headers->get('content-disposition'));
    }

    public function test_plan_premiacion_no_entrega_datos_sin_seleccionar_centro(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '20000009',
            'nombres' => 'Sin',
            'apellidos' => 'Centro',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro', null)
                ->has('colaboradores', 0)
                ->where('resumen.total_colaboradores', 0)
                ->has('cargos', 0)
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
            ]))
            ->assertNotFound();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.exportar', ['mes' => 9, 'anio' => 2026]))
            ->assertNotFound();

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-ausentismo'), [
                'colaborador_id' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
            ])
            ->assertSessionHasErrors('centro');
    }

    public function test_plan_premiacion_exportar_ud_incluye_las_metricas_de_seguridad_y_gente(): void
    {
        $user = $this->genteUser();
        Colaborador::create([
            'cedula' => '30000003',
            'nombres' => 'Andrea',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.exportar', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $tempPath = tempnam(sys_get_temp_dir(), 'plan-premiacion-');
        $this->assertNotFalse($tempPath);
        file_put_contents($tempPath, $response->streamedContent());

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($tempPath);
            $sheet = $spreadsheet->getActiveSheet();
            $this->assertSame('Pausas Activas (17,5%)', $sheet->getCell('C3')->getValue());
            $this->assertSame('EPP (17,5%)', $sheet->getCell('D3')->getValue());
            $this->assertSame('Resultado Seg.', $sheet->getCell('E3')->getValue());
            $this->assertSame('Ausentismo (7,5%)', $sheet->getCell('F3')->getValue());
            $this->assertSame('Llegadas Tarde (7,5%)', $sheet->getCell('G3')->getValue());
            $this->assertSame('Resultado Gente', $sheet->getCell('H3')->getValue());
            $this->assertSame('% Rechazos (11%)', $sheet->getCell('I3')->getValue());
            $this->assertSame('TOTAL 100%', $sheet->getCell('Q3')->getValue());
            $this->assertSame('100%', $sheet->getCell('F4')->getValue());
            $this->assertSame('100%', $sheet->getCell('G4')->getValue());
            $this->assertSame('15%', $sheet->getCell('H4')->getValue());
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($tempPath);
        }
    }

    public function test_plan_premiacion_exportar_uc_incluye_aci_y_gente(): void
    {
        $user = $this->genteUser();
        Colaborador::create([
            'cedula' => '30000005',
            'nombres' => 'Maria',
            'apellidos' => 'UD',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.exportar', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $tempPath = tempnam(sys_get_temp_dir(), 'plan-premiacion-');
        $this->assertNotFalse($tempPath);
        file_put_contents($tempPath, $response->streamedContent());

        try {
            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($tempPath);
            $sheet = $spreadsheet->getActiveSheet();
            $this->assertSame('% ACI (10%)', $sheet->getCell('C3')->getValue());
            $this->assertSame('% OWD Ruta (15%)', $sheet->getCell('D3')->getValue());
            $this->assertSame('% Calificaciones (10%)', $sheet->getCell('E3')->getValue());
            $this->assertSame('% DPO (5%)', $sheet->getCell('G3')->getValue());
            $this->assertSame('% Aus. (5%)', $sheet->getCell('H3')->getValue());
            $this->assertSame('% Marc. (5%)', $sheet->getCell('I3')->getValue());
            $this->assertSame('Resultado Gente', $sheet->getCell('J3')->getValue());
            $this->assertSame('% Rechazos (11%)', $sheet->getCell('K3')->getValue());
            $this->assertSame('TOTAL 100%', $sheet->getCell('S3')->getValue());
            $this->assertSame('100%', $sheet->getCell('G4')->getValue());
            $this->assertSame('100%', $sheet->getCell('H4')->getValue());
            $this->assertSame('100%', $sheet->getCell('I4')->getValue());
            $this->assertSame('15%', $sheet->getCell('J4')->getValue());
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($tempPath);
        }
    }

    public function test_plan_premiacion_filtra_por_cargo(): void
    {
        $user = $this->genteUser();

        Colaborador::create([
            'cedula' => '10000001',
            'nombres' => 'Carlos',
            'apellidos' => 'Chofer',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        Colaborador::create([
            'cedula' => '10000002',
            'nombres' => 'Ana',
            'apellidos' => 'Auxiliar',
            'cargo' => 'AUXILIAR DE REPARTO',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'cargo' => 'CONDUCTOR',
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->has('colaboradores', 1)
            ->where('colaboradores.0.cargo', 'CONDUCTOR')
        );
    }

    public function test_plan_premiacion_no_mezcla_cargo_entre_uc_y_ud(): void
    {
        $user = $this->genteUser();

        Colaborador::create([
            'cedula' => '10000003',
            'nombres' => 'Carlos',
            'apellidos' => 'Uc',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        Colaborador::create([
            'cedula' => '10000004',
            'nombres' => 'Ana',
            'apellidos' => 'Ud',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $responseUc = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'centro' => 'UC',
            'cargo' => 'CONDUCTOR',
        ]));

        $responseUc->assertOk();
        $responseUc->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->has('colaboradores', 1)
            ->where('filters.centro', 'UC')
            ->where('filters.cargo', 'CONDUCTOR')
            ->where('colaboradores.0.apellidos', 'Uc')
        );

        $responseUd = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'centro' => 'UD',
            'cargo' => 'CONDUCTOR',
        ]));

        $responseUd->assertOk();
        $responseUd->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->has('colaboradores', 1)
            ->where('filters.centro', 'UD')
            ->where('filters.cargo', 'CONDUCTOR')
            ->where('colaboradores.0.apellidos', 'Ud')
        );
    }

    public function test_plan_premiacion_divide_colaboradores_por_planeacion_y_cargo(): void
    {
        $user = $this->genteUser();

        $conductorUc = Colaborador::create([
            'cedula' => '20000001',
            'nombres' => 'Laura',
            'apellidos' => 'UC',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        $conductorUd = Colaborador::create([
            'cedula' => '20000002',
            'nombres' => 'Luis',
            'apellidos' => 'UD',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'is_active' => true,
        ]);

        $modulacionUc = Modulacion::create([
            'fecha' => '2026-09-15',
            'centro' => 'UC',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacionUc->id,
            'placa' => 'UC-001',
            'colaborador_id' => $conductorUc->id,
            'cedula' => $conductorUc->cedula,
            'nombres' => $conductorUc->nombres,
            'cargo' => 'CONDUCTOR',
        ]);

        $modulacionUd = Modulacion::create([
            'fecha' => '2026-09-16',
            'centro' => 'UD',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacionUd->id,
            'placa' => 'UD-001',
            'colaborador_id' => $conductorUd->id,
            'cedula' => $conductorUd->cedula,
            'nombres' => $conductorUd->nombres,
            'cargo' => 'CONDUCTOR',
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UC',
                'cargo' => 'CONDUCTOR',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('gente/plan-premiacion/index')
                ->has('colaboradores', 1)
                ->where('colaboradores.0.cedula', '20000001')
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UD',
                'cargo' => 'CONDUCTOR',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('gente/plan-premiacion/index')
                ->has('colaboradores', 1)
                ->where('colaboradores.0.cedula', '20000002')
            );
    }

    public function test_seguridad_ud_inicia_en_cero_y_suma_17_5_por_cada_indicador_manual(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000001',
            'nombres' => 'Camila',
            'apellidos' => 'UD',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        for ($i = 1; $i <= 4; $i++) {
            Aci::create([
                'folio' => "UD-ACI-{$i}",
                'colaborador_id' => $colab->id,
                'fecha_incidente' => '2026-09-10',
            ]);
        }

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('gente/plan-premiacion/index')
                ->where('colaboradores.0.resultado', fn ($value) => (float) $value === 0.0)
                ->where('colaboradores.0.porcentaje_pausas_activas_label', '0%')
                ->where('colaboradores.0.porcentaje_epp_label', '0%')
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UD',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('gente/plan-premiacion/show')
                ->has('metricas.pausas_activas')
                ->has('metricas.epp')
                ->missing('metricas.aci')
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-seguridad'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'pausas_activas',
            'centro' => 'UD',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado', 17.5)
                ->where('colaboradores.0.porcentaje_pausas_activas_label', '100%')
                ->where('colaboradores.0.porcentaje_epp_label', '0%')
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-seguridad'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'epp',
            'centro' => 'UD',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado', fn ($value) => (float) $value === 35.0)
                ->where('colaboradores.0.porcentaje_pausas_activas_label', '100%')
                ->where('colaboradores.0.porcentaje_epp_label', '100%')
            );
    }

    public function test_gente_ud_usa_ausentismo_y_llegadas_tarde_manual_con_peso_igual(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000004',
            'nombres' => 'Sofia',
            'apellidos' => 'UD',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado_asistencia', fn ($value) => (float) $value === 15.0)
                ->where('colaboradores.0.porcentaje_ausentismo_label', '100%')
                ->where('colaboradores.0.porcentaje_llegadas_tarde_label', '100%')
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UD',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('metricas.ausentismo')
                ->has('metricas.llegadas_tarde')
                ->missing('metricas.dpo')
                ->missing('metricas.marcaciones')
                ->where('metricas.ausentismo.peso', 7.5)
                ->where('metricas.llegadas_tarde.peso', 7.5)
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'ausentismo_ok' => true,
            'ausentismo_ud_ok' => false,
            'llegadas_tarde_ok' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado_asistencia', 7.5)
                ->where('colaboradores.0.porcentaje_ausentismo_label', '0%')
                ->where('colaboradores.0.porcentaje_llegadas_tarde_label', '100%')
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-gente'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'llegadas_tarde',
            'centro' => 'UD',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado_asistencia', fn ($value) => (float) $value === 0.0)
                ->where('colaboradores.0.porcentaje_ausentismo_label', '0%')
                ->where('colaboradores.0.porcentaje_llegadas_tarde_label', '0%')
            );
    }

    public function test_gente_uc_usa_dpo_ausentismo_y_marcaciones(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000006',
            'nombres' => 'Luis',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('metricas.dpo')
                ->has('metricas.ausentismo')
                ->has('metricas.marcaciones')
                ->missing('metricas.llegadas_tarde')
                ->where('metricas.ausentismo.peso', 5)
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'ausentismo_ok' => false,
            'ausentismo_ud_ok' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado_asistencia', 10)
                ->where('colaboradores.0.porcentaje_ausentismo_label', '0%')
            );
    }

    public function test_seguridad_uc_usa_aci_owd_calificaciones_y_rechaza_toggle_manual(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000002',
            'nombres' => 'Daniel',
            'apellidos' => 'UC',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        for ($i = 1; $i <= 4; $i++) {
            Aci::create([
                'folio' => "UD-ACI-{$i}",
                'colaborador_id' => $colab->id,
                'fecha_incidente' => '2026-09-10',
            ]);
        }

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.0.resultado', 4.4)
                ->where('colaboradores.0.porcentaje_pausas_activas_label', '0%')
                ->where('colaboradores.0.porcentaje_epp_label', '0%')
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-seguridad'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'epp',
            'centro' => 'UD',
        ])->assertForbidden();
        $this->assertDatabaseMissing('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
        ]);
    }

    public function test_plan_premiacion_excluye_datos_diarios_posteriores_a_hoy(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000003',
            'nombres' => 'Laura',
            'apellidos' => 'UC',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        Aci::create([
            'folio' => 'ACI-HOY-1',
            'colaborador_id' => $colab->id,
            'fecha_incidente' => '2026-11-29',
        ]);
        Aci::create([
            'folio' => 'ACI-FUTURO-1',
            'colaborador_id' => $colab->id,
            'fecha_incidente' => '2026-11-30',
        ]);

        $evaluacionHoy = EvaluacionOwd::create([
            'colaborador_id' => $colab->id,
            'fecha_evaluacion' => '2026-11-29 10:00:00',
        ]);
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacionHoy->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'OK',
        ]);
        $evaluacionFutura = EvaluacionOwd::create([
            'colaborador_id' => $colab->id,
            'fecha_evaluacion' => '2026-11-30 10:00:00',
        ]);
        EvaluacionOwdPregunta::create([
            'evaluacion_owd_id' => $evaluacionFutura->id,
            'actividad' => 'Ruta',
            'puntuacion' => 'No OK',
        ]);

        EventosTripulacion::create([
            'fecha' => '2026-11-29',
            'placa' => 'UD123',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'rechazos' => 1.5,
            'adherencia_tiempo' => 90,
        ]);
        EventosTripulacion::create([
            'fecha' => '2026-11-30',
            'placa' => 'UD123',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'rechazos' => 8,
            'adherencia_tiempo' => 10,
        ]);

        CorreccionMarcacion::create([
            'identificacion' => $colab->cedula,
            'fecha' => '2026-11-30',
            'nombre_completo' => $colab->nombre_completo,
        ]);
        DB::table('sac')->insert([
            'fecha' => '2026-11-30',
            'colaborador_id' => $colab->id,
            'responsable' => $colab->nombre_completo,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 11,
                'anio' => 2026,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('resumen.total_acis_mes', 1)
                ->where('colaboradores.0.aci_realizadas', 1)
                ->where('colaboradores.0.porcentaje_owd_ruta', 100)
                ->where('colaboradores.0.porcentaje_rechazos', 1.5)
                ->where('colaboradores.0.dias_rechazos', 1)
                ->where('colaboradores.0.porcentaje_adherencia_tiempo', 90)
                ->where('colaboradores.0.porcentaje_malas_marcaciones', 100)
                ->where('colaboradores.0.porcentaje_sac', 100)
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 11,
                'anio' => 2026,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.aci_realizadas', 1)
                ->where('metricas.owd.valor', 100)
                ->where('metricas.rechazos.valor', 100)
                ->where('metricas.sac.valor', 100)
            );
    }

    public function test_periodos_futuros_se_llevan_al_mes_actual_y_no_permiten_toggles(): void
    {
        $this->travelTo(Carbon::parse('2026-11-29 12:00:00'));
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000004',
            'nombres' => 'Mario',
            'apellidos' => 'UC',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        Aci::create([
            'folio' => 'ACI-HOY-2',
            'colaborador_id' => $colab->id,
            'fecha_incidente' => '2026-11-29',
        ]);
        Aci::create([
            'folio' => 'ACI-DICIEMBRE-1',
            'colaborador_id' => $colab->id,
            'fecha_incidente' => '2026-12-01',
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 12,
                'anio' => 2026,
                'meses_checklist' => '12',
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.mes', 11)
                ->where('filters.anio', 2026)
                ->where('filters.meses_checklist', '11')
                ->where('resumen.total_acis_mes', 1)
            );

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.show', [
                'colaborador' => $colab->id,
                'mes' => 12,
                'anio' => 2026,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('mes', 11)
                ->where('anio', 2026)
                ->where('colaborador.aci_realizadas', 1)
            );

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-ausentismo'), [
                'colaborador_id' => $colab->id,
                'mes' => 12,
                'anio' => 2026,
                'centro' => 'UC',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('mes');

        $this->assertDatabaseMissing('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 12,
            'anio' => 2026,
        ]);
    }
}
