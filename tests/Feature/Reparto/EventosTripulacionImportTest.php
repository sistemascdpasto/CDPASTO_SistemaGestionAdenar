<?php

namespace Tests\Feature\Reparto;

use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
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

    private function crearPlaneacion(string $centro, string $placa, string $transporte, string $cedula): void
    {
        Colaborador::create([
            'cedula' => $cedula,
            'nombres' => "Tripulante {$centro}",
            'apellidos' => 'Prueba',
            'cargo' => 'Conductor',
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
                'cargo' => 'Conductor',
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
            ->assertSessionHas('error', fn (string $error) => str_contains($error, 'Selecciona UC o UD'));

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
}
