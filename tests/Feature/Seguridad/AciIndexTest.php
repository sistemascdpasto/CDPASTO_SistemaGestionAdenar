<?php

namespace Tests\Feature\Seguridad;

use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AciIndexTest extends TestCase
{
    use RefreshDatabase;

    private function seguridadUser(): User
    {
        $role = Role::create(['name' => 'Seguridad', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function crearColaborador(string $cedula, string $nombres, string $centro): Colaborador
    {
        return Colaborador::create([
            'cedula' => $cedula, 'nombres' => $nombres, 'apellidos' => 'Apellido', 'estado_registro' => 'completo',
            'centro' => $centro, 'codigo_qr_skap' => strtoupper(substr(md5($cedula), 0, 8)),
        ]);
    }

    public function test_filtra_por_folio_mes_anio_colaborador_area_y_centro(): void
    {
        $user = $this->seguridadUser();

        $ana = $this->crearColaborador('900111111', 'Ana', 'UC');
        $beto = $this->crearColaborador('900222222', 'Beto', 'UD');

        Aci::create(['folio' => 'A1', 'fecha_incidente' => '2026-08-05', 'colaborador_id' => $ana->id, 'area' => 'Ruta']);
        Aci::create(['folio' => 'A2', 'fecha_incidente' => '2026-08-10', 'colaborador_id' => $beto->id, 'area' => 'Patios']);
        Aci::create(['folio' => 'A3', 'fecha_incidente' => '2026-05-10', 'colaborador_id' => $ana->id, 'area' => 'Ruta']);

        $porFolio = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'folio' => 'A1',
            'fecha_desde' => '2026-08-01',
            'fecha_hasta' => '2026-08-31',
        ]));
        $porFolio->assertInertia(fn ($page) => $page->where('acis.data.0.folio', 'A1')->where('acis.data', fn ($data) => count($data) === 1));

        $porMes = $this->actingAs($user)->get(route('seguridad.acis.index', ['mes' => '8', 'anio' => '2026']));
        $porMes->assertInertia(fn ($page) => $page->where('acis.data', fn ($data) => count($data) === 2));

        $porRangoDeFechas = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'fecha_desde' => '2026-08-06',
            'fecha_hasta' => '2026-08-31',
        ]));
        $porRangoDeFechas->assertInertia(fn ($page) => $page
            ->where('acis.data', fn ($data) => count($data) === 1)
            ->where('acis.data.0.folio', 'A2')
        );

        $porColaborador = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'colaborador' => 'Beto',
            'fecha_desde' => '2026-08-01',
            'fecha_hasta' => '2026-08-31',
        ]));
        $porColaborador->assertInertia(fn ($page) => $page->where('acis.data.0.folio', 'A2'));

        $porArea = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'area' => 'Patios',
            'fecha_desde' => '2026-08-01',
            'fecha_hasta' => '2026-08-31',
        ]));
        $porArea->assertInertia(fn ($page) => $page->where('acis.data.0.folio', 'A2'));

        $porCentro = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'centro' => 'UD',
            'fecha_desde' => '2026-08-01',
            'fecha_hasta' => '2026-08-31',
        ]));
        $porCentro->assertInertia(fn ($page) => $page->where('acis.data.0.folio', 'A2'));
    }

    public function test_tabla_de_colaboradores_muestra_un_solo_registro_por_persona(): void
    {
        $user = $this->seguridadUser();
        $ana = $this->crearColaborador('900121212', 'Ana', 'UC');
        $beto = $this->crearColaborador('900131313', 'Beto', 'UD');

        Aci::create(['folio' => 'AUG-1', 'fecha_incidente' => '2026-08-03', 'colaborador_id' => $ana->id]);
        Aci::create(['folio' => 'AUG-2', 'fecha_incidente' => '2026-08-22', 'colaborador_id' => $ana->id]);
        Aci::create(['folio' => 'SEP-1', 'fecha_incidente' => '2026-09-02', 'colaborador_id' => $beto->id]);

        $response = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'fecha_desde' => '2026-08-01',
            'fecha_hasta' => '2026-09-30',
        ]));

        $response->assertInertia(fn ($page) => $page
            ->where('colaboradores.total', 2)
            ->where('colaboradores.data', function ($rows) use ($ana, $beto) {
                $porColaborador = collect($rows)->keyBy('colaborador_id');

                return count($rows) === 2
                    && $porColaborador[$ana->id]['cantidad'] === 2
                    && $porColaborador[$beto->id]['cantidad'] === 1;
            })
        );
    }

    public function test_vista_precarga_mes_actual_y_aplica_su_rango_a_los_reportes(): void
    {
        $user = $this->seguridadUser();
        $colaborador = $this->crearColaborador('900141414', 'Actual', 'UC');
        $inicioMes = now()->startOfMonth();
        $finMes = now()->endOfMonth();

        Aci::create([
            'folio' => 'MES-ACTUAL',
            'fecha_incidente' => $inicioMes->copy()->addDay()->toDateString(),
            'colaborador_id' => $colaborador->id,
            'area' => 'Ruta',
        ]);
        Aci::create([
            'folio' => 'MES-ANTERIOR',
            'fecha_incidente' => $inicioMes->copy()->subDay()->toDateString(),
            'colaborador_id' => $colaborador->id,
            'area' => 'Patios',
        ]);

        $response = $this->actingAs($user)->get(route('seguridad.acis.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('filters.fecha_desde', $inicioMes->toDateString())
            ->where('filters.fecha_hasta', $finMes->toDateString())
            ->where('acis.total', 1)
            ->where('aciPorArea', fn ($areas) => count($areas) === 1 && $areas[0]['area'] === 'Ruta')
        );
    }

    public function test_indicador_por_area_respeta_el_rango_de_fechas(): void
    {
        $user = $this->seguridadUser();
        $colaborador = $this->crearColaborador('900111111', 'Ana', 'UC');

        Aci::create(['folio' => 'R1', 'fecha_incidente' => '2026-08-09', 'colaborador_id' => $colaborador->id, 'area' => 'Ruta']);
        Aci::create(['folio' => 'R2', 'fecha_incidente' => '2026-08-15', 'colaborador_id' => $colaborador->id, 'area' => 'Ruta']);
        Aci::create(['folio' => 'R3', 'fecha_incidente' => '2026-08-18', 'colaborador_id' => $colaborador->id, 'area' => 'Patios']);
        Aci::create(['folio' => 'R4', 'fecha_incidente' => '2026-09-01', 'colaborador_id' => $colaborador->id, 'area' => 'Patios']);

        $response = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'fecha_desde' => '2026-08-10',
            'fecha_hasta' => '2026-08-31',
        ]));

        $response->assertInertia(fn ($page) => $page
            ->where('aciPorArea', function ($areas) {
                $porArea = collect($areas)->keyBy('area');

                return count($porArea) === 2
                    && $porArea['Ruta']['cantidad'] === 1
                    && $porArea['Patios']['cantidad'] === 1;
            })
        );
    }

    public function test_cumplimiento_por_colaborador_se_calcula_por_mes_completo_en_el_rango(): void
    {
        $user = $this->seguridadUser();
        $ana = Colaborador::create([
            'cedula' => '900333333',
            'nombres' => 'Ana',
            'apellidos' => 'Andrade',
            'estado_registro' => 'completo',
            'codigo_qr_skap' => 'QR-ANA',
            'is_active' => true,
        ]);
        $beto = Colaborador::create([
            'cedula' => '900444444',
            'nombres' => 'Beto',
            'apellidos' => 'Bravo',
            'estado_registro' => 'completo',
            'codigo_qr_skap' => 'QR-BETO',
            'is_active' => true,
        ]);
        Colaborador::create([
            'cedula' => '900555555',
            'nombres' => 'Inactivo',
            'apellidos' => 'Colaborador',
            'estado_registro' => 'completo',
            'codigo_qr_skap' => 'QR-INACTIVO',
            'is_active' => false,
        ]);
        Colaborador::create([
            'cedula' => '900666666',
            'nombres' => 'Sin',
            'apellidos' => 'QR',
            'estado_registro' => 'completo',
            'is_active' => true,
        ]);

        foreach ([
            ['AUG-1', $ana, '2026-08-05'],
            ['AUG-2', $ana, '2026-08-20'],
            ['AUG-3', $ana, '2026-08-21'],
            ['AUG-4', $ana, '2026-08-22'],
            ['SEP-1', $ana, '2026-09-02'],
            ['SEP-2', $ana, '2026-09-20'],
            ['B-AUG-1', $beto, '2026-08-10'],
            ['B-AUG-2', $beto, '2026-08-11'],
            ['OUTSIDE', $ana, '2026-07-31'],
        ] as [$folio, $colaborador, $fecha]) {
            Aci::create([
                'folio' => $folio,
                'fecha_incidente' => $fecha,
                'colaborador_id' => $colaborador->id,
                'area' => 'Ruta',
            ]);
        }

        $response = $this->actingAs($user)->get(route('seguridad.acis.index', [
            'fecha_desde' => '2026-08-15',
            'fecha_hasta' => '2026-09-12',
        ]));

        $response->assertInertia(fn ($page) => $page
            ->where('cumplimiento.total', 4)
            ->where('cumplimiento.data', function ($rows) use ($ana, $beto) {
                $porColaboradorMes = collect($rows)->keyBy(fn ($row) => "{$row['colaborador_id']}-{$row['periodo']}");
                $anaAgosto = $porColaboradorMes["{$ana->id}-2026-08"];
                $anaSeptiembre = $porColaboradorMes["{$ana->id}-2026-09"];
                $betoAgosto = $porColaboradorMes["{$beto->id}-2026-08"];
                $betoSeptiembre = $porColaboradorMes["{$beto->id}-2026-09"];

                return $anaAgosto['cantidad'] === 4
                    && $anaAgosto['cumple'] === true
                    && $anaSeptiembre['cantidad'] === 2
                    && $anaSeptiembre['faltantes'] === 2
                    && $betoAgosto['cantidad'] === 2
                    && $betoAgosto['cumple'] === false
                    && $betoSeptiembre['cantidad'] === 0
                    && $betoSeptiembre['faltantes'] === 4;
            })
        );
    }

    public function test_historial_del_colaborador_se_limita_al_mes_seleccionado(): void
    {
        $user = $this->seguridadUser();
        $ana = $this->crearColaborador('900777777', 'Ana', 'UC');
        $beto = $this->crearColaborador('900888888', 'Beto', 'UD');

        Aci::create(['folio' => 'AUG-1', 'fecha_incidente' => '2026-08-03', 'colaborador_id' => $ana->id, 'area' => 'Ruta']);
        Aci::create(['folio' => 'AUG-2', 'fecha_incidente' => '2026-08-21', 'colaborador_id' => $ana->id, 'area' => 'Patios']);
        Aci::create(['folio' => 'SEP-1', 'fecha_incidente' => '2026-09-01', 'colaborador_id' => $ana->id, 'area' => 'Ruta']);
        Aci::create(['folio' => 'OTHER-COLLABORATOR', 'fecha_incidente' => '2026-08-22', 'colaborador_id' => $beto->id, 'area' => 'Ruta']);

        $response = $this->actingAs($user)->getJson(route('seguridad.acis.colaborador.historial', [
            'colaborador' => $ana->id,
            'periodo' => '2026-08',
        ]));

        $response->assertOk()
            ->assertJsonPath('historial.total', 2)
            ->assertJsonPath('historial.data.0.folio', 'AUG-2')
            ->assertJsonPath('historial.data.0.fecha_incidente', '2026-08-21')
            ->assertJsonPath('historial.data.1.folio', 'AUG-1');

        $responseRango = $this->actingAs($user)->getJson(route('seguridad.acis.colaborador.historial', [
            'colaborador' => $ana->id,
            'fecha_desde' => '2026-08-10',
            'fecha_hasta' => '2026-09-10',
        ]));

        $responseRango->assertOk()
            ->assertJsonPath('historial.total', 2)
            ->assertJsonPath('historial.data.0.folio', 'SEP-1')
            ->assertJsonPath('historial.data.1.folio', 'AUG-2');
    }

    public function test_historial_del_colaborador_valida_el_periodo(): void
    {
        $user = $this->seguridadUser();
        $colaborador = $this->crearColaborador('900999999', 'Ana', 'UC');

        $response = $this->actingAs($user)->getJson(route('seguridad.acis.colaborador.historial', [
            'colaborador' => $colaborador->id,
            'periodo' => '2026-13',
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('periodo');

        $rangoInvertido = $this->actingAs($user)->getJson(route('seguridad.acis.colaborador.historial', [
            'colaborador' => $colaborador->id,
            'fecha_desde' => '2026-08-30',
            'fecha_hasta' => '2026-08-01',
        ]));

        $rangoInvertido->assertUnprocessable()
            ->assertJsonValidationErrors('fecha_hasta');
    }

    public function test_show_devuelve_el_detalle_completo_del_reporte(): void
    {
        $user = $this->seguridadUser();
        $ana = $this->crearColaborador('900111111', 'Ana', 'UC');

        $aci = Aci::create([
            'folio' => 'D1', 'fecha_incidente' => '2026-08-05', 'colaborador_id' => $ana->id,
            'descripcion' => 'Descripción de prueba', 'area' => 'Ruta',
        ]);

        $response = $this->actingAs($user)->get(route('seguridad.acis.show', $aci));

        $response->assertInertia(fn ($page) => $page
            ->component('seguridad/acis/show')
            ->where('aci.folio', 'D1')
            ->where('aci.descripcion', 'Descripción de prueba')
            ->where('aci.colaborador.nombres', 'Ana'));
    }
}
