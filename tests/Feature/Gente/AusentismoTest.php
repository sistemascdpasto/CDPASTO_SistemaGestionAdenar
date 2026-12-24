<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\GeovictoriaAsistencia;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AusentismoTest extends TestCase
{
    use RefreshDatabase;

    private function genteUser(): User
    {
        $role = Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_vista_calcula_ausentismo_uc_con_planeacion_y_campo_entrada(): void
    {
        $user = $this->genteUser();
        [$mes, $anio, $fecha] = $this->periodoAnterior();
        $sinEntrada = $this->colaborador('10000001', 'Sin', 'Entrada', 'UC');
        $conEntrada = $this->colaborador('10000002', 'Con', 'Entrada', 'UC');
        $sinRegistro = $this->colaborador('10000003', 'Sin', 'Registro', 'UC');
        $sinProgramacion = $this->colaborador('10000004', 'Sin', 'Programacion', 'UC');
        $ud = $this->colaborador('10000005', 'No', 'Aplicar', 'UD');

        $this->programar($sinEntrada, 'UC', $fecha);
        $this->programar($conEntrada, 'UC', $fecha);
        $this->programar($sinRegistro, 'UC', $fecha);
        $this->programar($ud, 'UD', $fecha);
        GeovictoriaAsistencia::create([
            'identificador' => $conEntrada->cedula,
            'fecha' => $fecha,
            'entrada' => '07:00',
        ]);
        GeovictoriaAsistencia::create([
            'identificador' => $sinEntrada->cedula,
            'fecha' => $fecha,
            'entrada' => null,
        ]);

        $this->actingAs($user)
            ->get(route('gente.ausentismo.index', ['mes' => $mes, 'anio' => $anio]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('gente/ausentismo/index')
                ->where('colaboradores', function ($rows) use ($sinEntrada, $conEntrada, $sinRegistro, $sinProgramacion, $ud, $fecha) {
                    $porId = collect($rows)->keyBy('id');

                    return ! Schema::hasTable('ausentismos')
                        && isset($porId[$sinEntrada->id], $porId[$conEntrada->id], $porId[$sinRegistro->id], $porId[$sinProgramacion->id])
                        && ! isset($porId[$ud->id])
                        && $porId[$sinEntrada->id]['estado_label'] === '0%'
                        && $porId[$sinEntrada->id]['fechas_sin_entrada'] === [$fecha]
                        && $porId[$sinRegistro->id]['estado_label'] === '0%'
                        && $porId[$conEntrada->id]['estado_label'] === '100%'
                        && $porId[$sinProgramacion->id]['estado_label'] === '100%';
                }));
    }

    public function test_calculo_considera_toda_la_programacion_del_mes_y_excluye_los_meses_vecinos(): void
    {
        $user = $this->genteUser();
        [$mes, $anio] = $this->periodoAnterior();
        $colaborador = $this->colaborador('15000001', 'Mes', 'Completo', 'UC');
        $inicio = Carbon::create($anio, $mes, 1)->startOfMonth();
        $fin = $inicio->copy()->endOfMonth();
        $fechasProgramadas = [
            $inicio->toDateString(),
            $fin->toDateString(),
            $inicio->copy()->subDay()->toDateString(),
            $fin->copy()->addDay()->toDateString(),
        ];

        foreach ($fechasProgramadas as $fecha) {
            $this->programar($colaborador, 'UC', $fecha);
        }

        GeovictoriaAsistencia::create([
            'identificador' => $colaborador->cedula,
            'fecha' => $fin->toDateString(),
            'entrada' => '07:00',
        ]);

        $this->actingAs($user)
            ->get(route('gente.ausentismo.index', ['mes' => $mes, 'anio' => $anio]))
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($rows) use ($colaborador, $inicio, $fin) {
                    $row = collect($rows)->firstWhere('id', $colaborador->id);

                    return $row['fechas_programadas'] === [
                        $inicio->toDateString(),
                        $fin->toDateString(),
                    ]
                        && $row['fechas_sin_entrada'] === [$inicio->toDateString()]
                        && $row['estado_label'] === '0%';
                }));
    }

    public function test_captura_manual_uc_con_observacion_prevalece_y_puede_restablecerse(): void
    {
        $user = $this->genteUser();
        [$mes, $anio, $fecha] = $this->periodoAnterior();
        $colaborador = $this->colaborador('20000001', 'Ana', 'Rojas', 'UC');
        $this->programar($colaborador, 'UC', $fecha);
        GeovictoriaAsistencia::create([
            'identificador' => $colaborador->cedula,
            'fecha' => $fecha,
            'entrada' => '',
        ]);

        $this->actingAs($user)
            ->post(route('gente.ausentismo.actualizar'), [
                'colaborador_id' => $colaborador->id,
                'mes' => $mes,
                'anio' => $anio,
                'manual' => true,
                'ausentismo_ok' => true,
                'ausentismo_observacion' => 'Validado manualmente.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colaborador->id,
            'mes' => $mes,
            'anio' => $anio,
            'ausentismo_ok' => true,
            'ausentismo_manualizado' => true,
            'ausentismo_observacion' => 'Validado manualmente.',
        ]);

        $mesAnterior = Carbon::create($anio, $mes, 1)->subMonthNoOverflow();
        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', [
                'mes' => $mesAnterior->month,
                'anio' => $mesAnterior->year,
                'centro' => 'UC',
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($rows) use ($colaborador) {
                    $row = collect($rows)->firstWhere('id', $colaborador->id);

                    return $row['porcentaje_ausentismo_label'] === '100%'
                        && $row['ausentismo_es_manual'] === false;
                }));

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => $mes, 'anio' => $anio, 'centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($rows) use ($colaborador) {
                    $row = collect($rows)->firstWhere('id', $colaborador->id);

                    return $row['porcentaje_ausentismo_label'] === '100%'
                        && $row['ausentismo_es_manual'] === true
                        && $row['ausentismo_observacion'] === 'Validado manualmente.';
                }));

        $this->actingAs($user)
            ->post(route('gente.ausentismo.actualizar'), [
                'colaborador_id' => $colaborador->id,
                'mes' => $mes,
                'anio' => $anio,
                'manual' => false,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('checklist_plan_premiacion', [
            'colaborador_id' => $colaborador->id,
            'ausentismo_manualizado' => false,
            'ausentismo_observacion' => null,
        ]);

        $this->actingAs($user)
            ->get(route('gente.plan-premiacion.index', ['mes' => $mes, 'anio' => $anio, 'centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores', function ($rows) use ($colaborador) {
                    $row = collect($rows)->firstWhere('id', $colaborador->id);

                    return $row['porcentaje_ausentismo_label'] === '0%'
                        && $row['ausentismo_es_manual'] === false;
                }));
    }

    public function test_ausentismo_manual_no_permite_colaboradores_ud(): void
    {
        $user = $this->genteUser();
        [$mes, $anio] = $this->periodoAnterior();
        $colaborador = $this->colaborador('30000001', 'Colaborador', 'UD', 'UD');

        $this->actingAs($user)
            ->post(route('gente.ausentismo.actualizar'), [
                'colaborador_id' => $colaborador->id,
                'mes' => $mes,
                'anio' => $anio,
                'manual' => true,
                'ausentismo_ok' => false,
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('checklist_plan_premiacion', [
            'colaborador_id' => $colaborador->id,
            'mes' => $mes,
            'anio' => $anio,
        ]);
    }

    private function periodoAnterior(): array
    {
        $fecha = Carbon::today()->subMonthNoOverflow()->startOfMonth()->addDays(4);

        return [$fecha->month, $fecha->year, $fecha->toDateString()];
    }

    private function colaborador(string $cedula, string $nombres, string $apellidos, string $centro): Colaborador
    {
        return Colaborador::create([
            'cedula' => $cedula,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'cargo' => 'Auxiliar',
            'area' => 'Operativa',
            'centro' => $centro,
            'is_active' => true,
        ]);
    }

    private function programar(Colaborador $colaborador, string $centro, string $fecha): void
    {
        $modulacion = Modulacion::create([
            'fecha' => $fecha,
            'centro' => $centro,
        ]);

        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'ABC123',
            'colaborador_id' => $colaborador->id,
            'cedula' => $colaborador->cedula,
        ]);
    }
}
