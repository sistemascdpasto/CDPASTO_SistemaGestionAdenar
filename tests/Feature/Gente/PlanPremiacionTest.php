<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\ColaboradorCalificacion;
use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\EvaluacionOwd;
use App\Models\Seguridad\EvaluacionOwdPregunta;
use App\Models\GeovictoriaAsistencia;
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

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'plan-premiacion.anio_inicio' => 2026,
            'plan-premiacion.mes_inicio' => 1,
        ]);
    }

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
                'mes' => 9,
                'anio' => 2026,
            ]);
        }
        ColaboradorCalificacion::create([
            'identificacion' => '123456',
            'colaborador' => 'Juan Perez',
            'modulo' => 'Modulo otro mes',
            'nota_modulo' => 0,
            'centro_distribucion' => 'UC',
            'mes' => 10,
            'anio' => 2026,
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

                return (float) $c[$colab->id]['promedio_calificaciones'] === 92.5
                    && $c[$colab->id]['promedio_calificaciones_label'] === '92.5%';
            }));
    }

    public function test_plan_premiacion_uses_manual_dpo_with_a_hundred_percent_default(): void
    {
        $user = $this->genteUser();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('dpo_academy'));

        $colabManual = Colaborador::create([
            'cedula' => '555555',
            'nombres' => 'Sponge',
            'apellidos' => 'Bob',
            'cargo' => 'Cocinero',
            'area' => 'Operativa',
            'centro' => 'UC',
            'codigo_qr_skap' => 'S0KGTNLE',
            'is_active' => true,
        ]);

        $colabPredeterminado = Colaborador::create([
            'cedula' => '666666',
            'nombres' => 'Patrick',
            'apellidos' => 'Star',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'codigo_qr_skap' => 'PATRICK123',
            'is_active' => true,
        ]);

        $filtros = [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ];

        $this->actingAs($user)->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colabs) use ($colabManual, $colabPredeterminado) {
                    $c = collect($colabs)->keyBy('id');

                    return (float) $c[$colabManual->id]['porcentaje_dpo'] === 100.0
                        && $c[$colabManual->id]['porcentaje_dpo_label'] === '100%'
                        && $c[$colabManual->id]['dpo_observacion'] === null
                        && (float) $c[$colabPredeterminado->id]['porcentaje_dpo'] === 100.0
                        && $c[$colabPredeterminado->id]['porcentaje_dpo_label'] === '100%';
                }));

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-dpo'), [
            'colaborador_id' => $colabManual->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'dpo_ok' => '0',
            'dpo_observacion' => 'No completó las actividades.',
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colabManual->id,
            'mes' => 9,
            'anio' => 2026,
            'dpo_ok' => false,
            'dpo_observacion' => 'No completó las actividades.',
        ]);

        $this->actingAs($user)->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colabs) use ($colabManual) {
                    $manual = collect($colabs)->keyBy('id')[$colabManual->id];

                    return (float) $manual['porcentaje_dpo'] === 0.0
                        && $manual['porcentaje_dpo_label'] === '0%'
                        && $manual['dpo_observacion'] === 'No completó las actividades.';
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
        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-gente'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
            'tipo' => 'ausentismo',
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

        $colabDescansoNoEfectivo = Colaborador::create([
            'cedula' => '11223345',
            'nombres' => 'Maria',
            'apellidos' => 'Lopez',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        GeovictoriaAsistencia::create([
            'identificador' => '99887766',
            'fecha' => '2026-09-02',
            'exceso_jornada' => true,
            'descanso_no_efectivo' => false,
        ]);
        GeovictoriaAsistencia::create([
            'identificador' => '11223345',
            'fecha' => '2026-09-03',
            'exceso_jornada' => false,
            'descanso_no_efectivo' => true,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('gente/plan-premiacion/index')
            ->where('colaboradores', function ($colabs) use ($colabEnMalas, $colabLimpio, $colabDescansoNoEfectivo) {
                $c = collect($colabs)->keyBy('id');

                return (float) $c[$colabEnMalas->id]['porcentaje_malas_marcaciones'] === 0.0
                    && $c[$colabEnMalas->id]['porcentaje_malas_marcaciones_label'] === '0%'
                    && $c[$colabEnMalas->id]['malas_marcaciones_tiene_incidencia'] === true
                    && (float) $c[$colabDescansoNoEfectivo->id]['porcentaje_malas_marcaciones'] === 0.0
                    && (float) $c[$colabLimpio->id]['porcentaje_malas_marcaciones'] === 100.0
                    && $c[$colabLimpio->id]['porcentaje_malas_marcaciones_label'] === '100%';
            }));
    }

    public function test_marcaciones_manual_prevalece_sobre_incidencias_y_guarda_observacion(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '99887765',
            'nombres' => 'Ana',
            'apellidos' => 'Rojas',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $incidencia = GeovictoriaAsistencia::create([
            'identificador' => '99887765',
            'fecha' => '2026-09-02',
            'exceso_jornada' => true,
            'descanso_no_efectivo' => false,
        ]);

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-marcaciones'), [
            'colaborador_id' => $colaborador->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'malas_marcaciones_ok' => true,
            'malas_marcaciones_observacion' => 'Validado manualmente.',
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colaborador->id,
            'mes' => 9,
            'anio' => 2026,
            'malas_marcaciones_ok' => true,
            'malas_marcaciones_observacion' => 'Validado manualmente.',
        ]);

        $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('colaboradores', function ($colaboradores) use ($colaborador) {
                $row = collect($colaboradores)->keyBy('id')[$colaborador->id];

                return (float) $row['porcentaje_malas_marcaciones'] === 100.0
                    && $row['malas_marcaciones_tiene_incidencia'] === true
                    && $row['malas_marcaciones_manual'] === true
                    && $row['malas_marcaciones_observacion'] === 'Validado manualmente.';
            }));

        $incidencia->update(['exceso_jornada' => false]);
        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-marcaciones'), [
            'colaborador_id' => $colaborador->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'malas_marcaciones_ok' => false,
            'malas_marcaciones_observacion' => 'Revisión manual con incumplimiento.',
        ])->assertRedirect();

        $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('colaboradores', function ($colaboradores) use ($colaborador) {
                $row = collect($colaboradores)->keyBy('id')[$colaborador->id];

                return (float) $row['porcentaje_malas_marcaciones'] === 0.0
                    && $row['malas_marcaciones_tiene_incidencia'] === false
                    && $row['malas_marcaciones_manual'] === false
                    && $row['malas_marcaciones_observacion'] === 'Revisión manual con incumplimiento.';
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

        // Same-day values are summed; the divisor is the two dates with data.
        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-05',
            'placa' => 'ABC123',
            'centro' => 'UD',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 3.5,
        ]);
        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-05',
            'placa' => 'ABC124',
            'centro' => 'UD',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 1,
        ]);

        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-10',
            'placa' => 'ABC123',
            'centro' => 'UD',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 4.5,
        ]);
        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-15',
            'placa' => 'ABC123',
            'centro' => 'UD',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => null,
        ]);
        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-05',
            'placa' => 'UC-ABC123',
            'centro' => 'UC',
            'documento' => '55443322',
            'nombre' => 'Mario Bros',
            'rechazos' => 100,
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

                return (float) $c[$colabConRechazos->id]['porcentaje_rechazos'] === 4.5
                    && $c[$colabConRechazos->id]['porcentaje_rechazos_label'] === '4.5%'
                    && $c[$colabConRechazos->id]['dias_rechazos'] === 2
                    && $c[$colabSinRechazos->id]['porcentaje_rechazos'] === null
                    && $c[$colabSinRechazos->id]['porcentaje_rechazos_label'] === 'N/A';
            }));
    }

    public function test_plan_premiacion_calcula_checklists_importados_para_el_dia_asignado(): void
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

        $modulacion = Modulacion::create([
            'fecha' => '2026-09-12',
            'centro' => 'UD',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'XYZ987',
            'colaborador_id' => $colab->id,
            'cedula' => $colab->cedula,
            'nombres' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
        ]);

        \App\Models\Reparto\EventosTripulacion::create([
            'fecha' => '2026-09-12',
            'placa' => 'XYZ987',
            'centro' => 'UD',
            'documento' => '66778899',
            'nombre' => 'Yoshi Dino',
            'cargo' => 'CONDUCTOR',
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
                    && $c[$colab->id]['porcentaje_checklist_pre_label'] === '100%'
                    && $c[$colab->id]['dias_checklist_pre_evaluables'] === 1
                    && $c[$colab->id]['dias_checklist_pre_cumplidos'] === 1
                    && (float) $c[$colab->id]['puntos_checklist_pre'] === 3.75
                    && (float) $c[$colab->id]['porcentaje_checklist_post'] === 100.0
                    && $c[$colab->id]['porcentaje_checklist_post_label'] === '100%'
                    && (float) $c[$colab->id]['puntos_checklist_post'] === 3.75
                    && (float) $c[$colab->id]['puntos_novedades'] === 3.75
                    && $c[$colab->id]['porcentaje_inspeccion_5s'] === null
                    && $c[$colab->id]['puntos_inspeccion_5s'] === null
                    && (float) $c[$colab->id]['resultado_flota'] === 11.25;
            }));
    }

    public function test_plan_premiacion_calcula_el_promedio_mensual_por_dias_asignados_y_pesos(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '77665544',
            'nombres' => 'Laura',
            'apellidos' => 'Diaz',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $preRealizados = [1, 2, 4, 6, 7, 8, 9];
        $postRealizados = [1, 3, 4, 5, 7];

        for ($dia = 1; $dia <= 10; $dia++) {
            $fecha = Carbon::create(2026, 9, $dia)->toDateString();
            $modulacion = Modulacion::create([
                'fecha' => $fecha,
                'centro' => 'UD',
            ]);
            ModulacionItem::create([
                'modulacion_id' => $modulacion->id,
                'placa' => "UD-{$dia}",
                'colaborador_id' => $colab->id,
                'cedula' => $colab->cedula,
                'nombres' => $colab->nombre_completo,
                'cargo' => 'CONDUCTOR',
            ]);

            if ($dia === 10) {
                continue;
            }

            EventosTripulacion::create([
                'fecha' => $fecha,
                'placa' => "UD-{$dia}",
                'centro' => 'UD',
                'documento' => $colab->cedula,
                'nombre' => $colab->nombre_completo,
                'cargo' => 'CONDUCTOR',
                'adherencia_checklist_pre' => in_array($dia, $preRealizados, true) ? 88 : 0,
                'adherencia_checklist_post' => in_array($dia, $postRealizados, true) ? 96 : 0,
            ]);
        }

        EventosTripulacion::create([
            'fecha' => '2026-09-10',
            'placa' => 'UD-OTRO-VEHICULO',
            'centro' => 'UD',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
            'adherencia_checklist_pre' => 100,
            'adherencia_checklist_post' => 100,
        ]);
        EventosTripulacion::create([
            'fecha' => '2026-09-11',
            'placa' => 'UD-NO-ASIGNADO',
            'centro' => 'UD',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
            'adherencia_checklist_pre' => 100,
            'adherencia_checklist_post' => 100,
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 9,
            'meses_checklist' => 9,
            'anio' => 2026,
            'centro' => 'UD',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('colaboradores', function ($colaboradores) use ($colab) {
                $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                return (float) $fila['porcentaje_checklist_pre'] === 77.78
                    && $fila['dias_checklist_pre_evaluables'] === 9
                    && $fila['dias_checklist_pre_cumplidos'] === 7
                    && (float) $fila['puntos_checklist_pre'] === 2.92
                    && (float) $fila['porcentaje_checklist_post'] === 55.56
                    && $fila['dias_checklist_post_evaluables'] === 9
                    && $fila['dias_checklist_post_cumplidos'] === 5
                    && (float) $fila['puntos_checklist_post'] === 2.08
                    && (float) $fila['puntos_novedades'] === 3.75
                    && (float) $fila['resultado_flota'] === 8.75;
            }));
    }

    public function test_checklist_post_and_5s_each_keep_their_own_component_weight(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '77665545',
            'nombres' => 'Pedro',
            'apellidos' => 'Rojas',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-18',
            'centro' => 'UD',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UD-5S',
            'doc_tras' => 'DT-123',
            'colaborador_id' => $colab->id,
            'cedula' => $colab->cedula,
            'nombres' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'UD-5S', 'is_active' => true]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => '2026-12-18',
            'centro' => 'UD',
            'colaborador_id' => $colab->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colab->id,
            'tipo' => 'original',
            'asignado_en' => '2026-12-18 08:00:00',
        ]);
        $evaluacion = $asignacion->evaluacion()->create([
            'estado' => 'realizada',
            'fecha_realizacion' => '2026-12-18 09:00:00',
        ]);
        $evaluacion->evidencias()->create([
            'inspeccion_id' => $inspeccion->id,
            'archivo_path' => 'flota/inspecciones-5s/prueba.jpg',
            'nombre_original' => 'prueba.jpg',
        ]);
        EventosTripulacion::create([
            'fecha' => '2026-12-18',
            'placa' => 'UD-5S',
            'centro' => 'UD',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
            'adherencia_checklist_pre' => 88,
            'adherencia_checklist_post' => 100,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 12,
                'anio' => 2026,
                'centro' => 'UD',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_checklist_pre'] === 100.0
                        && (float) $fila['porcentaje_checklist_post'] === 100.0
                        && $fila['dias_5s_evaluables'] === 1
                        && (float) $fila['porcentaje_inspeccion_5s'] === 100.0
                        && (float) $fila['puntos_checklist_pre'] === 3.75
                        && (float) $fila['puntos_checklist_post'] === 3.75
                        && (float) $fila['puntos_inspeccion_5s'] === 3.75
                        && (float) $fila['puntos_novedades'] === 3.75
                        && (float) $fila['resultado_flota'] === 15.0;
                }));
    }

    public function test_inspeccion_5s_sin_evento_diario_no_agrega_dias_a_checklists_pre_ni_post(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '77665546',
            'nombres' => 'Ana',
            'apellidos' => 'Rojas',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $modulacion = Modulacion::create([
            'fecha' => '2026-12-18',
            'centro' => 'UD',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UD-5S-SIN-EVENTO',
            'doc_tras' => 'DT-124',
            'colaborador_id' => $colab->id,
            'cedula' => $colab->cedula,
            'nombres' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
        ]);
        $vehiculo = Vehiculo::create(['placa' => 'UD-5S-SIN-EVENTO', 'is_active' => true]);
        $inspeccion = VehiculoInspeccion5s::create([
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id' => $vehiculo->id,
            'fecha' => '2026-12-18',
            'centro' => 'UD',
            'colaborador_id' => $colab->id,
        ]);
        $asignacion = $inspeccion->asignaciones()->create([
            'colaborador_id' => $colab->id,
            'tipo' => 'original',
            'asignado_en' => '2026-12-18 08:00:00',
        ]);
        $evaluacion = $asignacion->evaluacion()->create([
            'estado' => 'realizada',
            'fecha_realizacion' => '2026-12-18 09:00:00',
        ]);
        $evaluacion->evidencias()->create([
            'inspeccion_id' => $inspeccion->id,
            'archivo_path' => 'flota/inspecciones-5s/sin-evento.jpg',
            'nombre_original' => 'sin-evento.jpg',
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 12,
                'anio' => 2026,
                'centro' => 'UD',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return $fila['dias_checklist_pre_evaluables'] === 0
                        && $fila['dias_checklist_post_evaluables'] === 0
                        && $fila['dias_5s_evaluables'] === 1
                        && (float) $fila['porcentaje_inspeccion_5s'] === 100.0
                        && (float) $fila['resultado_flota'] === 7.5;
                }));
    }

    public function test_plan_premiacion_novedades_defaults_to_100_and_toggles_to_zero_changing_flota_score(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '88888889',
            'nombres' => 'Novedades',
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $periodo = now()->subMonth();
        $fechaAsignada = $periodo->copy()->startOfMonth()->toDateString();
        $modulacion = Modulacion::create([
            'fecha' => $fechaAsignada,
            'centro' => 'UD',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UD-NOVEDADES',
            'colaborador_id' => $colab->id,
            'cedula' => $colab->cedula,
            'nombres' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
        ]);
        EventosTripulacion::create([
            'fecha' => $fechaAsignada,
            'placa' => 'UD-NOVEDADES',
            'centro' => 'UD',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'cargo' => 'CONDUCTOR',
            'adherencia_checklist_pre' => 100,
            'adherencia_checklist_post' => 100,
        ]);
        $filtros = [
            'mes' => $periodo->month,
            'anio' => $periodo->year,
            'centro' => 'UD',
        ];
        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 100.0
                        && (float) $fila['puntos_novedades'] === 3.75
                        && (float) $fila['resultado_flota'] === 11.25;
                }));

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-novedades'), [
                'colaborador_id' => $colab->id,
                ...$filtros,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => $periodo->month,
            'anio' => $periodo->year,
            'novedades_ok' => false,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 0.0
                        && (float) $fila['puntos_novedades'] === 0.0
                        && (float) $fila['resultado_flota'] === 7.5;
                }));
    }

    public function test_novedades_is_na_for_non_drivers_until_manually_assigned_and_then_uses_all_flota_weight(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '88888890',
            'nombres' => 'Andrea',
            'apellidos' => 'Administradora',
            'cargo' => 'Administradora',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $conductorSinEvento = Colaborador::create([
            'cedula' => '88888892',
            'nombres' => 'Carlos',
            'apellidos' => 'Sin Evento',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $filtros = [
            'mes' => now()->subMonth()->month,
            'anio' => now()->subMonth()->year,
            'centro' => 'UD',
        ];

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab, $conductorSinEvento): bool {
                    $filas = collect($colaboradores)->keyBy('id');
                    $filaNoConductor = $filas->get($colab->id);
                    $filaSinEvento = $filas->get($conductorSinEvento->id);

                    return $filaNoConductor['porcentaje_novedades'] === null
                        && $filaNoConductor['puntos_novedades'] === null
                        && $filaNoConductor['resultado_flota'] === null
                        && $filaSinEvento['porcentaje_novedades'] === null
                        && $filaSinEvento['puntos_novedades'] === null
                        && $filaSinEvento['resultado_flota'] === null;
                }));

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-novedades'), [
                'colaborador_id' => $colab->id,
                ...$filtros,
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 100.0
                        && (float) $fila['peso_novedades'] === 15.0
                        && (float) $fila['puntos_novedades'] === 15.0
                        && (float) $fila['resultado_flota'] === 15.0
                        && abs(
                            $fila['calificacion_total']
                            - ($fila['resultado'] + $fila['resultado_asistencia'] + $fila['resultado_reparto'] + 15)
                        ) < 0.01;
                }));

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-novedades'), [
                'colaborador_id' => $colab->id,
                ...$filtros,
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 0.0
                        && (float) $fila['puntos_novedades'] === 0.0
                        && (float) $fila['resultado_flota'] === 0.0
                        && abs(
                            $fila['calificacion_total']
                            - ($fila['resultado'] + $fila['resultado_asistencia'] + $fila['resultado_reparto'])
                        ) < 0.01;
                }));
    }

    public function test_novedades_manual_puede_guardar_observacion_y_restaurar_la_regla_actual(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '88888895',
            'nombres' => 'Andrea',
            'apellidos' => 'Auxiliar',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        $filtros = [
            'mes' => now()->subMonth()->month,
            'anio' => now()->subMonth()->year,
            'centro' => 'UD',
        ];

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-novedades'), [
            'colaborador_id' => $colab->id,
            ...$filtros,
            'manual' => true,
            'novedades_ok' => false,
            'novedades_observacion' => 'No cumple el criterio.',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 0.0
                        && $fila['novedades_es_manual'] === true
                        && $fila['novedades_observacion'] === 'No cumple el criterio.';
                }));

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-novedades'), [
            'colaborador_id' => $colab->id,
            ...$filtros,
            'manual' => true,
            'novedades_ok' => true,
            'novedades_observacion' => 'Corrección realizada.',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_novedades'] === 100.0
                        && $fila['novedades_es_manual'] === true
                        && $fila['novedades_observacion'] === 'Corrección realizada.';
                }));

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-novedades'), [
            'colaborador_id' => $colab->id,
            ...$filtros,
            'manual' => false,
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => $filtros['mes'],
            'anio' => $filtros['anio'],
            'novedades_ok' => null,
            'novedades_observacion' => null,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', $filtros))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return $fila['porcentaje_novedades'] === null
                        && $fila['novedades_es_manual'] === false
                        && $fila['novedades_observacion'] === null;
                }));
    }

    public function test_flota_checklist_uses_event_cargo_for_each_assigned_date(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '88888891',
            'nombres' => 'Camilo',
            'apellidos' => 'Diaz',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        foreach ([
            ['fecha' => '2026-09-12', 'cargo' => 'Conductor', 'placa' => 'UD-CARGO-1'],
            ['fecha' => '2026-09-13', 'cargo' => 'Auxiliar', 'placa' => 'UD-CARGO-2'],
            ['fecha' => '2026-09-14', 'cargo' => null, 'placa' => 'UD-CARGO-3'],
        ] as $dia) {
            $modulacion = Modulacion::create([
                'fecha' => $dia['fecha'],
                'centro' => 'UD',
            ]);
            ModulacionItem::create([
                'modulacion_id' => $modulacion->id,
                'placa' => $dia['placa'],
                'colaborador_id' => $colab->id,
                'cedula' => $colab->cedula,
                'nombres' => $colab->nombre_completo,
                'cargo' => 'Conductor',
            ]);
            if ($dia['cargo'] !== null) {
                EventosTripulacion::create([
                    'fecha' => $dia['fecha'],
                    'placa' => $dia['placa'],
                    'centro' => 'UD',
                    'documento' => $colab->cedula,
                    'nombre' => $colab->nombre_completo,
                    'cargo' => $dia['cargo'],
                    'adherencia_checklist_pre' => 100,
                    'adherencia_checklist_post' => 0,
                ]);
            }
        }

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UD',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($colab): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($colab->id);

                    return (float) $fila['porcentaje_checklist_pre'] === 100.0
                        && $fila['dias_checklist_pre_evaluables'] === 1
                        && $fila['dias_checklist_pre_cumplidos'] === 1
                        && (float) $fila['porcentaje_novedades'] === 100.0
                        && (float) $fila['resultado_flota'] === 7.5;
                }));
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

    public function test_checklists_solo_aplican_a_conductores(): void
    {
        $user = $this->genteUser();
        $noConductor = Colaborador::create([
            'cedula' => '88000011',
            'nombres' => 'Administrativo',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar de reparto',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UC',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($colaboradores) use ($noConductor): bool {
                    $fila = collect($colaboradores)->keyBy('id')->get($noConductor->id);

                    return $fila['porcentaje_checklist_pre'] === null
                        && $fila['porcentaje_checklist_pre_label'] === 'N/A'
                        && $fila['porcentaje_checklist_post'] === null
                        && $fila['porcentaje_checklist_post_label'] === 'N/A';
                }));

        $this->assertDatabaseMissing('checklist_plan_premiacion', [
            'colaborador_id' => $noConductor->id,
            'mes' => 9,
            'anio' => 2026,
        ]);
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
            'mes' => 9,
            'anio' => 2026,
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
            'area' => 'Operativa',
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
            ->get(route('gente.plan-premiacion.exportar', ['mes' => 9, 'anio' => 2026]))
            ->assertNotFound();

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.actualizar-ausentismo'), [
                'colaborador_id' => $colab->id,
                'mes' => 9,
                'anio' => 2026,
                'manual' => true,
                'ausentismo_ok' => true,
            ])
            ->assertForbidden();
    }

    public function test_plan_premiacion_solo_consulta_y_guarda_periodos_desde_octubre_de_2026(): void
    {
        config([
            'plan-premiacion.anio_inicio' => 2026,
            'plan-premiacion.mes_inicio' => 10,
        ]);

        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '20000010',
            'nombres' => 'Datos',
            'apellidos' => 'Reales',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        Aci::create([
            'folio' => 'ACI-ANTES-INICIO',
            'colaborador_id' => $colaborador->id,
            'fecha_incidente' => '2026-09-30',
        ]);
        Aci::create([
            'folio' => 'ACI-DESDE-INICIO',
            'colaborador_id' => $colaborador->id,
            'fecha_incidente' => '2026-10-01',
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UC',
                'meses_checklist' => '9',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.mes', 10)
                ->where('filters.anio', 2026)
                ->where('filters.meses_checklist', '10')
                ->where('periodo_minimo.mes', 10)
                ->where('periodo_minimo.anio', 2026)
                ->where('resumen.total_acis_mes', 1));

        $export = $this->actingAs($user)->get(route('gente.plan-premiacion.exportar', [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
        ]));
        $export->assertOk();
        $this->assertStringContainsString(
            'plan_premiacion_2026_10.xlsx',
            $export->headers->get('content-disposition'),
        );

        $this->actingAs($user)
            ->post(route('gente.plan-premiacion.toggle-novedades'), [
                'colaborador_id' => $colaborador->id,
                'mes' => 9,
                'anio' => 2026,
                'centro' => 'UC',
            ])
            ->assertSessionHasErrors('mes');

        $this->assertDatabaseMissing('checklist_plan_premiacion', [
            'colaborador_id' => $colaborador->id,
            'mes' => 9,
            'anio' => 2026,
        ]);
    }

    public function test_admin_plan_premiacion_detail_route_is_removed(): void
    {
        $this->actingAs($this->genteUser())
            ->get('/modules/gente/plan-premiacion/7?anio=2026&centro=UC&mes=12')
            ->assertNotFound();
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
            $this->assertSame('Inspección 5S (3,75 pts)', $sheet->getCell('P3')->getValue());
            $this->assertSame('Novedades (3,75 pts conductor / 15 pts no conductor)', $sheet->getCell('Q3')->getValue());
            $this->assertSame('Resultado Flota (15 pts)', $sheet->getCell('R3')->getValue());
            $this->assertSame('TOTAL 100%', $sheet->getCell('S3')->getValue());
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
            $this->assertSame('Inspección 5S (3,75 pts)', $sheet->getCell('R3')->getValue());
            $this->assertSame('Novedades (3,75 pts conductor / 15 pts no conductor)', $sheet->getCell('S3')->getValue());
            $this->assertSame('Resultado Flota (15 pts)', $sheet->getCell('T3')->getValue());
            $this->assertSame('TOTAL 100%', $sheet->getCell('U3')->getValue());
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

        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-gente'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'ausentismo',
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

    public function test_configuracion_mensual_de_gente_cambia_entre_reglas_automaticas_y_capturas_manuales_uc(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000007',
            'nombres' => 'Laura',
            'apellidos' => 'UC',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        ChecklistPlanPremiacion::create([
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'dpo_ok' => false,
            'ausentismo_ok' => false,
            'ausentismo_manualizado' => true,
            'malas_marcaciones_ok' => false,
        ]);

        $this->actingAs($user)->post(route('gente.plan-premiacion.configurar-gente'), [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'modo_gente' => 'automatico',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modo_gente', 'automatico')
                ->where('colaboradores.0.porcentaje_dpo_label', '100%')
                ->where('colaboradores.0.porcentaje_ausentismo_label', '100%')
                ->where('colaboradores.0.porcentaje_malas_marcaciones_label', '100%')
            );

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-dpo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'dpo_ok' => true,
        ])->assertSessionHasErrors('modo_gente');
        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'manual' => true,
            'ausentismo_ok' => true,
        ])->assertSessionHasErrors('modo_gente');

        $this->actingAs($user)->post(route('gente.plan-premiacion.configurar-gente'), [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UC',
            'modo_gente' => 'manual',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modo_gente', 'manual')
                ->where('colaboradores.0.porcentaje_dpo_label', '0%')
                ->where('colaboradores.0.porcentaje_ausentismo_label', '0%')
                ->where('colaboradores.0.porcentaje_malas_marcaciones_label', '0%')
            );
        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'manual' => false,
        ])->assertSessionHasErrors('modo_gente');

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'dpo_ok' => false,
            'ausentismo_ok' => false,
            'ausentismo_manualizado' => true,
            'malas_marcaciones_ok' => false,
        ]);
    }

    public function test_modo_automatico_de_gente_ud_usa_valores_base_y_manual_conserva_las_capturas(): void
    {
        $user = $this->genteUser();
        $colab = Colaborador::create([
            'cedula' => '30000008',
            'nombres' => 'Camila',
            'apellidos' => 'UD',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UD',
            'is_active' => true,
        ]);
        ChecklistPlanPremiacion::create([
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'ausentismo_ud_ok' => false,
            'llegadas_tarde_ok' => false,
        ]);

        $this->actingAs($user)->post(route('gente.plan-premiacion.configurar-gente'), [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
            'modo_gente' => 'automatico',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modo_gente', 'automatico')
                ->where('colaboradores.0.porcentaje_ausentismo_label', '100%')
                ->where('colaboradores.0.porcentaje_llegadas_tarde_label', '100%')
            );
        $this->actingAs($user)->post(route('gente.plan-premiacion.toggle-gente'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'tipo' => 'ausentismo',
            'centro' => 'UD',
        ])->assertSessionHasErrors('modo_gente');

        $this->actingAs($user)->post(route('gente.plan-premiacion.configurar-gente'), [
            'mes' => 9,
            'anio' => 2026,
            'centro' => 'UD',
            'modo_gente' => 'manual',
        ])->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => 9, 'anio' => 2026, 'centro' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modo_gente', 'manual')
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

        $this->actingAs($user)->post(route('gente.plan-premiacion.actualizar-ausentismo'), [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'manual' => true,
            'ausentismo_ok' => false,
            'ausentismo_observacion' => 'Validado manualmente.',
        ])->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colab->id,
            'mes' => 9,
            'anio' => 2026,
            'ausentismo_ok' => false,
            'ausentismo_manualizado' => true,
            'ausentismo_observacion' => 'Validado manualmente.',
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

    public function test_plan_premiacion_usa_el_mes_completo_para_reparto_y_limita_otros_indicadores_a_hoy(): void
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
            'centro' => 'UC',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'rechazos' => 1.5,
            'adherencia_tiempo' => 90,
        ]);
        EventosTripulacion::create([
            'fecha' => '2026-11-30',
            'placa' => 'UD123',
            'centro' => 'UC',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'rechazos' => 8,
            'adherencia_tiempo' => 10,
        ]);
        EventosTripulacion::create([
            'fecha' => '2026-12-01',
            'placa' => 'UD123',
            'centro' => 'UC',
            'documento' => $colab->cedula,
            'nombre' => $colab->nombre_completo,
            'rechazos' => 100,
            'adherencia_tiempo' => 0,
        ]);

        $modulacion = Modulacion::create([
            'fecha' => '2026-11-29',
            'centro' => 'UC',
        ]);
        $modulacionItem = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UD123',
            'doc_tras' => 'OTM-SAC-FUTURO',
            'colaborador_id' => $colab->id,
            'cedula' => $colab->cedula,
        ]);
        DB::table('sac')->insert([
            'fecha' => '2026-11-30',
            'anio' => '2026',
            'mes' => '11',
            'documento_transporte' => 'OTM-SAC-FUTURO',
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $modulacionItem->id,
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
                ->where('colaboradores.0.porcentaje_rechazos', 4.75)
                ->where('colaboradores.0.dias_rechazos', 2)
                ->where('colaboradores.0.porcentaje_adherencia_tiempo', 50)
                ->where('colaboradores.0.porcentaje_malas_marcaciones', 100)
                ->where('colaboradores.0.porcentaje_sac', 100)
            );

    }

    public function test_sac_califica_a_toda_la_tripulacion_del_documento_en_el_mes_y_anio_de_modulacion(): void
    {
        $user = $this->genteUser();
        $conductor = Colaborador::create([
            'cedula' => '31000001',
            'nombres' => 'Ana',
            'apellidos' => 'Conductora',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $auxiliar = Colaborador::create([
            'cedula' => '31000002',
            'nombres' => 'Luis',
            'apellidos' => 'Auxiliar',
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $otroEquipo = Colaborador::create([
            'cedula' => '31000003',
            'nombres' => 'Mario',
            'apellidos' => 'OtroEquipo',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);

        $modulacionNoviembre = Modulacion::create([
            'fecha' => '2026-11-18',
            'centro' => 'UC',
        ]);
        $modulacionItemNoviembre = ModulacionItem::create([
            'modulacion_id' => $modulacionNoviembre->id,
            'placa' => 'UC-SAC1',
            'doc_tras' => 'OTM-SAC-310',
            'colaborador_id' => $conductor->id,
            'cedula' => $conductor->cedula,
            'tripulacion' => [
                [
                    'colaborador_id' => $conductor->id,
                    'cedula' => $conductor->cedula,
                    'nombres' => $conductor->nombre_completo,
                ],
                [
                    'colaborador_id' => $auxiliar->id,
                    'cedula' => $auxiliar->cedula,
                    'nombres' => $auxiliar->nombre_completo,
                ],
            ],
        ]);

        $modulacionOctubre = Modulacion::create([
            'fecha' => '2026-10-18',
            'centro' => 'UC',
        ]);
        ModulacionItem::create([
            'modulacion_id' => $modulacionOctubre->id,
            'placa' => 'UC-SAC2',
            'doc_tras' => 'OTM-SAC-310',
            'colaborador_id' => $otroEquipo->id,
            'cedula' => $otroEquipo->cedula,
        ]);

        DB::table('sac')->insert([
            'fecha' => '2026-11-18',
            'anio' => '2026',
            'mes' => '11',
            'documento_transporte' => 'OTM-SAC-310',
            'modulacion_id' => $modulacionNoviembre->id,
            'modulacion_item_id' => $modulacionItemNoviembre->id,
            'responsable' => $otroEquipo->nombre_completo,
            'cumplimiento_cierre' => 'NO CUMPLE',
        ]);

        $response = $this->actingAs($user)->get(route('gente.plan-premiacion.index', [
            'mes' => 11,
            'anio' => 2026,
            'centro' => 'UC',
        ]));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('colaboradores', function ($colabs) use ($conductor, $auxiliar, $otroEquipo) {
                $porId = collect($colabs)->keyBy('id');

                return (float) $porId[$conductor->id]['porcentaje_sac'] === 0.0
                    && (float) $porId[$auxiliar->id]['porcentaje_sac'] === 0.0
                    && (float) $porId[$otroEquipo->id]['porcentaje_sac'] === 100.0;
            }));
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
            ->post(route('gente.plan-premiacion.actualizar-ausentismo'), [
                'colaborador_id' => $colab->id,
                'mes' => 12,
                'anio' => 2026,
                'manual' => true,
                'ausentismo_ok' => false,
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
