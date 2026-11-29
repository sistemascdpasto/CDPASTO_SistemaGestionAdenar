<?php

namespace Tests\Feature\Reparto;

use App\Models\Reparto\AlertaVelocidadCurva;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EventosTripulacionImportTest extends TestCase
{
    use RefreshDatabase;

    private const FECHA = '2026-11-29';

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Reparto', 'web');
    }

    private function usuarioReparto(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Reparto');

        return $user;
    }

    private function crearPlaneacion(
        string $centro,
        string $placa,
        string $transporte,
        string $cedula,
        string $cargo = 'Conductor'
    ): void
    {
        Colaborador::create([
            'cedula' => $cedula,
            'nombres' => "Tripulante {$centro}",
            'apellidos' => 'Prueba',
            'cargo' => $cargo,
            'is_active' => true,
        ]);

        $modulacion = Modulacion::create([
            'fecha' => self::FECHA,
            'centro' => $centro,
        ]);

        ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => $placa,
            'doc_tras' => $transporte,
            'tripulacion' => [[
                'cedula' => $cedula,
                'nombres' => "Tripulante {$centro}",
                'cargo' => $cargo,
            ]],
        ]);
    }

    private function archivoEventos(string $transporte, string $placa): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'eventos.csv',
            "TRANSPORTE,PLACA\n{$transporte},{$placa}\n"
        );
    }

    public function test_importa_con_la_planeacion_ud_aunque_uc_tenga_la_misma_fecha(): void
    {
        $this->crearPlaneacion('UC', 'UC123', 'OTM-UC', '90000001');
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.index', ['centro_plan' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('fechas_planeaciones', 2));

        $this->actingAs($user)
            ->post(route('reparto.eventos-tripulacion.store'), [
                'archivo' => $this->archivoEventos('OTM-UD', 'UD456'),
                'fecha_planeacion' => self::FECHA,
                'centro_plan' => 'UD',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('eventos_tripulacion', [
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
        ]);
        $this->assertDatabaseMissing('eventos_tripulacion', [
            'fecha' => self::FECHA,
            'placa' => 'UC123',
            'documento' => '90000001',
        ]);
    }

    public function test_el_cargo_guardado_se_toma_de_la_planeacion_y_no_del_excel(): void
    {
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002', 'Auxiliar de Planeación');
        EventosTripulacion::create([
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'cargo' => 'Cargo anterior',
        ]);
        $archivo = UploadedFile::fake()->createWithContent(
            'eventos.csv',
            "TRANSPORTE,PLACA,CARGO\nOTM-UD,UD456,Cargo del Excel\n"
        );

        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.eventos-tripulacion.store'), [
                'archivo' => $archivo,
                'fecha_planeacion' => self::FECHA,
                'centro_plan' => 'UD',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('eventos_tripulacion', [
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'cargo' => 'AUXILIAR DE PLANEACIÓN',
        ]);
        $this->assertDatabaseMissing('eventos_tripulacion', [
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'cargo' => 'CARGO DEL EXCEL',
        ]);
    }

    public function test_index_no_muestra_eventos_sin_un_centro_seleccionado(): void
    {
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');
        EventosTripulacion::create([
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'nombre' => 'Tripulante UD Prueba',
        ]);
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', '')
                ->where('eventos.total', 0)
                ->has('eventos.data', 0)
            );

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.index', ['centro_plan' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro_plan', 'UD')
                ->where('eventos.total', 1)
            );
    }

    public function test_index_no_muestra_eventos_de_la_planeacion_del_otro_centro_en_la_misma_fecha(): void
    {
        $this->crearPlaneacion('UC', 'UC123', 'OTM-UC', '90000001');
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');
        EventosTripulacion::create([
            'fecha' => self::FECHA,
            'placa' => 'UC123',
            'doc_transporte' => 'OTM-UC',
            'documento' => '90000001',
            'nombre' => 'Tripulante UC Prueba',
        ]);
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.index', ['centro_plan' => 'UC']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('eventos.total', 1)
                ->where('eventos.data.0.placa', 'UC123')
            );

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.index', ['centro_plan' => 'UD']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('eventos.total', 0)
                ->has('eventos.data', 0)
            );
    }

    public function test_importacion_pide_seleccionar_centro_si_hay_dos_planeaciones_para_la_fecha(): void
    {
        $this->crearPlaneacion('UC', 'UC123', 'OTM-UC', '90000001');
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');

        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.eventos-tripulacion.store'), [
                'archivo' => $this->archivoEventos('OTM-UD', 'UD456'),
                'fecha_planeacion' => self::FECHA,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('centro_plan');

        $this->assertDatabaseCount('eventos_tripulacion', 0);
    }

    public function test_importacion_requiere_centro_aunque_solo_exista_una_planeacion(): void
    {
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');

        $this->actingAs($this->usuarioReparto())
            ->post(route('reparto.eventos-tripulacion.store'), [
                'archivo' => $this->archivoEventos('OTM-UD', 'UD456'),
                'fecha_planeacion' => self::FECHA,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('centro_plan');

        $this->assertDatabaseCount('eventos_tripulacion', 0);
    }

    public function test_plantilla_usa_la_planeacion_del_centro_seleccionado(): void
    {
        $this->crearPlaneacion('UC', 'UC123', 'OTM-UC', '90000001');
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');

        $response = $this->actingAs($this->usuarioReparto())
            ->get(route('reparto.eventos-tripulacion.template', [
                'fecha' => self::FECHA,
                'centro_plan' => 'UD',
            ]));

        $response->assertOk();
        $tempPath = tempnam(sys_get_temp_dir(), 'eventos-tripulacion-');
        $this->assertNotFalse($tempPath);
        file_put_contents($tempPath, $response->streamedContent());

        try {
            $spreadsheet = IOFactory::createReader('Xlsx')->load($tempPath);
            $this->assertSame('OTM-UD', $spreadsheet->getActiveSheet()->getCell('A2')->getValue());
            $this->assertSame('UD456', $spreadsheet->getActiveSheet()->getCell('B2')->getValue());
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($tempPath);
        }
    }

    public function test_plantilla_y_exportacion_requieren_centro(): void
    {
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.template', ['fecha' => self::FECHA]))
            ->assertRedirect()
            ->assertSessionHasErrors('centro_plan');

        $this->actingAs($user)
            ->get(route('reparto.eventos-tripulacion.exportar'))
            ->assertRedirect()
            ->assertSessionHasErrors('centro_plan');
    }

    public function test_actualizar_sigue_funcionando_sin_filtro_de_centro(): void
    {
        $this->crearPlaneacion('UD', 'UD456', 'OTM-UD', '90000002');
        AlertaVelocidadCurva::create([
            'fecha' => self::FECHA,
            'nombre' => 'UD456',
            'cantidad_eventos' => 4,
        ]);
        $user = $this->usuarioReparto();

        $this->actingAs($user)
            ->post(route('reparto.eventos-tripulacion.refresh'))
            ->assertRedirect(route('reparto.eventos-tripulacion.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('eventos_tripulacion', 0);

        EventosTripulacion::create([
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'nombre' => 'Tripulante UD Prueba',
        ]);

        $this->actingAs($user)
            ->post(route('reparto.eventos-tripulacion.refresh'))
            ->assertRedirect(route('reparto.eventos-tripulacion.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('eventos_tripulacion', [
            'fecha' => self::FECHA,
            'placa' => 'UD456',
            'documento' => '90000002',
            'total_eventos' => 4,
        ]);
        $this->assertDatabaseCount('eventos_tripulacion', 1);
    }
}
