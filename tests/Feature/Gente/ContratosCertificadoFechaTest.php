<?php

namespace Tests\Feature\Gente;

use App\Http\Controllers\Gente\ContratosController;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ContratoProrroga;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use App\Models\Seguridad\ColaboradorCargo;
use Barryvdh\DomPDF\PDF as DomPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContratosCertificadoFechaTest extends TestCase
{
    use RefreshDatabase;

    private array $viewData = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_los_certificados_muestran_la_fecha_de_descarga_sin_modificar_fechas_guardadas(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-12-31');
        $cargo = ColaboradorCargo::create([
            'colaborador_id' => $colaborador->id,
            'cargo' => 'Conductor',
            'area' => 'Reparto',
            'perfil' => 'Conducir el vehículo asignado.',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2027-12-31',
            'estado' => 'ACTIVO',
        ]);
        $this->prepararPdfMock();

        $controller = app(ContratosController::class);
        $controller->exportarCertificadoLaboralPdf($colaborador);
        $controller->exportarCertificadoLaboralConFuncionesPdf($colaborador);

        $fechaDescarga = '15 de enero de 2027';
        $this->assertSame($fechaDescarga, $this->viewData['gente.certificado-laboral-pdf']['fechaFin']);
        $this->assertSame($fechaDescarga, $this->viewData['gente.certificado-laboral-con-funciones-pdf']['fechaFin']);
        $this->assertSame(
            $fechaDescarga,
            $this->viewData['gente.certificado-laboral-con-funciones-pdf']['cargos']->first()['fecha_fin'],
        );
        $this->assertSame('2027-12-31', $colaborador->contratos()->first()->fresh()->fecha_fin->toDateString());
        $this->assertSame('2027-12-31', $cargo->fresh()->fecha_fin->toDateString());
    }

    public function test_los_certificados_conservan_la_fecha_final_contractual_que_ya_paso(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-01-10');
        $this->prepararPdfMock();

        $controller = app(ContratosController::class);
        $controller->exportarCertificadoLaboralPdf($colaborador);
        $controller->exportarCertificadoLaboralConFuncionesPdf($colaborador);

        $fechaFinalContractual = '10 de enero de 2027';
        $this->assertSame($fechaFinalContractual, $this->viewData['gente.certificado-laboral-pdf']['fechaFin']);
        $this->assertSame(
            $fechaFinalContractual,
            $this->viewData['gente.certificado-laboral-con-funciones-pdf']['fechaFin'],
        );
    }

    public function test_los_certificados_usan_la_fecha_actual_si_no_hay_contrato_ni_fecha_finalizacion(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = Colaborador::create([
            'cedula' => '800100201',
            'nombres' => 'Carlos',
            'apellidos' => 'Ramírez',
            'cargo' => 'Auxiliar',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->assertFechaHastaCertificado('15 de enero de 2027', $colaborador);
    }

    public function test_contrato_vigente_con_finalizacion_confirmada_usa_esa_fecha(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-12-31', '2027-01-10');

        $this->assertFechaHastaCertificado('10 de enero de 2027', $colaborador);
    }

    public function test_prorroga_vigente_sin_finalizacion_usa_la_fecha_actual(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-01-10');
        $this->crearProrroga($colaborador, '2027-01-31');

        $this->assertFechaHastaCertificado('15 de enero de 2027', $colaborador);
    }

    public function test_prorroga_vigente_con_finalizacion_usa_la_fecha_confirmada(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-01-10', '2027-01-12');
        $this->crearProrroga($colaborador, '2027-01-31');

        $this->assertFechaHastaCertificado('12 de enero de 2027', $colaborador);
    }

    public function test_prorroga_vencida_usa_su_fecha_aunque_haya_finalizacion_confirmada(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-01-10', '2027-01-05');
        $this->crearProrroga($colaborador, '2027-01-12');

        $this->assertFechaHastaCertificado('12 de enero de 2027', $colaborador);
    }

    public function test_contrato_vencido_usa_su_fecha_aunque_haya_finalizacion_confirmada(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow('2027-01-15 10:30:00');
        $colaborador = $this->crearColaboradorConContrato('2027-01-10', '2027-01-05');

        $this->assertFechaHastaCertificado('10 de enero de 2027', $colaborador);
    }

    public function test_la_vigencia_se_compara_con_la_fecha_actual_de_colombia(): void
    {
        $this->autenticarUsuarioGente();
        Carbon::setTestNow(Carbon::parse('2027-01-15 04:30:00', 'UTC'));
        $colaborador = $this->crearColaboradorConContrato('2027-01-15');

        $this->assertFechaHastaCertificado('14 de enero de 2027', $colaborador);
    }

    private function crearColaboradorConContrato(
        string $fechaFin,
        ?string $fechaFinalizacion = null,
        string $cedula = '800100200',
    ): Colaborador
    {
        $colaborador = Colaborador::create([
            'cedula' => $cedula,
            'nombres' => 'Carlos',
            'apellidos' => 'Ramírez',
            'cargo' => 'Auxiliar',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => $fechaFin,
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => $fechaFin,
            'fecha_finalizacion' => $fechaFinalizacion,
        ]);

        return $colaborador;
    }

    private function crearProrroga(Colaborador $colaborador, string $fechaFin): void
    {
        $contrato = $colaborador->contratos()->firstOrFail();

        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => auth()->id(),
            'fecha_anterior' => $contrato->fecha_fin,
            'fecha_inicio' => $contrato->fecha_fin->copy()->addDay(),
            'fecha_nueva' => $fechaFin,
            'tipo' => 'prorroga',
        ]);
    }

    private function assertFechaHastaCertificado(string $fechaEsperada, Colaborador $colaborador): void
    {
        $this->prepararPdfMock();

        $controller = app(ContratosController::class);
        $controller->exportarCertificadoLaboralPdf($colaborador);
        $controller->exportarCertificadoLaboralConFuncionesPdf($colaborador);

        $this->assertSame($fechaEsperada, $this->viewData['gente.certificado-laboral-pdf']['fechaFin']);
        $this->assertSame(
            $fechaEsperada,
            $this->viewData['gente.certificado-laboral-con-funciones-pdf']['fechaFin'],
        );
    }

    private function autenticarUsuarioGente(): void
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        $this->actingAs($user);
    }

    private function prepararPdfMock(): void
    {
        $pdf = \Mockery::mock(DomPdf::class);
        $pdf->shouldReceive('setPaper')
            ->twice()
            ->with('a4', 'portrait')
            ->andReturnSelf();
        $pdf->shouldReceive('download')
            ->twice()
            ->andReturnUsing(fn (string $filename): Response => new Response($filename));

        Pdf::shouldReceive('loadView')
            ->twice()
            ->withArgs(function (string $view, array $data): bool {
                $this->viewData[$view] = $data;

                return true;
            })
            ->andReturn($pdf);
    }
}
