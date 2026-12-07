<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\Cargo;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ColaboradorContratoAuditoria;
use App\Models\Gente\ContratoProrroga;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorPruebaPeriodo;
use App\Models\Seguridad\Entrenamiento;
use App\Services\Gente\ContratoVigenciaService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ColaboradorRegistrosDuranteContratoTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function genteUser(): User
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        return $user;
    }

    private function colaboradorCompleto(): Colaborador
    {
        return Colaborador::create([
            'cedula' => '800100200',
            'nombres' => 'Carlos',
            'apellidos' => 'Ramírez',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
    }

    private function crearContrato(Colaborador $colaborador, array $attributes = []): ColaboradorContrato
    {
        return $colaborador->contratos()->create(array_merge([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ], $attributes));
    }

    public function test_a_prorroga_cannot_reduce_the_current_contract_vigency(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        $colaborador->update(['fecha_retiro_empresa' => '2026-12-31']);

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            ['fecha_retiro_empresa' => '2023-04-06'],
        )->assertSessionHasErrors(['fecha_retiro_empresa']);

        $this->assertSame('2026-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
        $this->assertSame(0, $colaborador->prorrogas()->count());
    }

    public function test_it_rejects_a_prorroga_when_no_persisted_contract_exists(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
        ]);

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_inicio_prorroga' => '2027-01-01',
                'fecha_retiro_empresa' => '2027-12-31',
            ],
        )->assertSessionHasErrors('contrato_id');

        $this->assertSame(0, $colaborador->prorrogas()->count());
    }

    public function test_it_rejects_a_prorroga_when_the_contract_is_missing_start_or_end_date(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, ['fecha_fin' => null]);

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_inicio_prorroga' => '2027-01-01',
                'fecha_retiro_empresa' => '2027-12-31',
            ],
        )->assertSessionHasErrors('contrato_id');

        $this->assertSame(0, $contrato->prorrogas()->count());
    }

    public function test_prorroga_contract_id_is_not_nullable_in_the_database(): void
    {
        $columns = collect(DB::select("PRAGMA table_info('contrato_prorrogas')"));
        $contratoId = $columns->firstWhere('name', 'contrato_id');

        $this->assertNotNull($contratoId);
        $this->assertSame(1, (int) $contratoId->notnull);
    }

    public function test_it_removes_the_current_contract_and_its_extensions_without_deleting_the_colaborador(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'cargo' => 'Auxiliar',
            'tipo_contrato' => 'Otro',
            'tipo_contrato_otro' => 'Contrato especial',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
            'centro' => 'SUR',
        ]);
        $contrato = $this->crearContrato($colaborador);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'Auxiliar',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.contratos.datos.destroy', $colaborador))
            ->assertRedirect();

        $colaboradorActualizado = $colaborador->fresh();
        $this->assertModelExists($colaboradorActualizado);
        $this->assertNull($colaboradorActualizado->fecha_ingreso_empresa);
        $this->assertNull($colaboradorActualizado->fecha_retiro_empresa);
        $this->assertSame('AUXILIAR', $colaboradorActualizado->cargo);
        $this->assertSame('AUXILIAR', $colaboradorActualizado->cargoActual?->cargo);
        $this->assertNull($colaboradorActualizado->tipo_contrato);
        $this->assertNull($colaboradorActualizado->tipo_contrato_otro);
        $this->assertSame('SUR', $colaboradorActualizado->centro);
        $this->assertDatabaseMissing('colaborador_contratos', ['id' => $contrato->id]);
        $this->assertDatabaseMissing('contrato_prorrogas', ['contrato_id' => $contrato->id]);
        $this->assertSame(0, $colaboradorActualizado->prorrogas()->count());
    }

    public function test_it_deletes_only_the_selected_contract_extension_and_its_document(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2027-12-31',
            'is_active' => true,
        ]);
        $contrato = $this->crearContrato($colaborador, ['fecha_fin' => '2027-12-31']);
        Storage::fake('private');
        $documentoPath = 'colaboradores/prorrogas/soporte.pdf';
        Storage::disk('private')->put($documentoPath, 'contenido');

        $prorroga = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_inicio' => '2027-01-01',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
            'documento_path' => $documentoPath,
            'documento_nombre' => 'soporte.pdf',
        ]);
        $otroRegistro = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2027-12-31',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.contratos.prorrogas.destroy', [$colaborador, $prorroga]))
            ->assertRedirect();

        $this->assertSoftDeleted('contrato_prorrogas', ['id' => $prorroga->id]);
        $this->assertSoftDeleted('preavisos', ['prorroga_id' => $prorroga->id]);
        $this->assertModelExists($otroRegistro);
        $this->assertSame('2027-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
        $this->assertTrue($colaborador->fresh()->is_active);
        Storage::disk('private')->assertExists($documentoPath);
    }

    public function test_it_deletes_previous_employment_history_without_changing_current_contract_data(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'ha_trabajado_antes' => 'si',
            'cargo_anterior' => 'Responsable de reparto',
            'fecha_ultima_laboral' => '2024-06-30',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2027-12-31',
            'motivo_retiro' => 'Renuncia',
            'motivo_retiro_observaciones' => 'Observación del contrato actual',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.contratos.antecedente.destroy', $colaborador))
            ->assertRedirect();

        $colaboradorActualizado = $colaborador->fresh();
        $this->assertSame('no', $colaboradorActualizado->ha_trabajado_antes);
        $this->assertNull($colaboradorActualizado->cargo_anterior);
        $this->assertNull($colaboradorActualizado->fecha_ultima_laboral);
        $this->assertSame('2025-01-01', $colaboradorActualizado->fecha_ingreso_empresa->toDateString());
        $this->assertSame('2027-12-31', $colaboradorActualizado->fecha_retiro_empresa->toDateString());
        $this->assertSame('Renuncia', $colaboradorActualizado->motivo_retiro);
        $this->assertSame('Observación del contrato actual', $colaboradorActualizado->motivo_retiro_observaciones);
    }

    public function test_it_does_not_clear_contract_data_after_a_confirmed_finalization(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
            'is_active' => false,
        ]);
        $contrato = $this->crearContrato($colaborador, ['estado' => 'finalizado']);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2026-12-31',
            'tipo' => 'finalizacion',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.contratos.datos.destroy', $colaborador))
            ->assertForbidden();

        $this->assertSame('2025-01-01', $colaborador->fresh()->fecha_ingreso_empresa->toDateString());
    }

    public function test_it_stores_the_prorroga_start_date_and_rejects_dates_before_the_current_contract_ends(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $this->crearContrato($colaborador);
        $colaborador->update(['fecha_retiro_empresa' => '2026-12-31']);

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_inicio_prorroga' => '2027-01-11',
                'fecha_retiro_empresa' => '2027-02-10',
            ],
        )->assertRedirect();

        $prorroga = $colaborador->prorrogas()->firstOrFail();
        $this->assertSame('2027-01-11', $prorroga->fecha_inicio->toDateString());
        $this->assertSame('2027-02-10', $prorroga->fecha_nueva->toDateString());

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
            [
                'fecha_inicio_prorroga' => '2026-12-31',
                'fecha_retiro_empresa' => '2027-02-10',
            ],
        )->assertSessionHasErrors('fecha_inicio_prorroga');

        $this->assertSame(1, $colaborador->prorrogas()->count());
    }

    public function test_updating_and_deleting_the_latest_extension_recalculates_the_current_end_date(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, ['fecha_fin' => '2026-12-31']);
        $colaborador->update(['fecha_retiro_empresa' => '2026-12-31']);
        $prorroga = app(ContratoVigenciaService::class)->agregarProrroga($colaborador, [
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_inicio' => '2027-01-01',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ], $contrato);

        $this->assertSame('2027-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());

        $this->actingAs($user)->patch(
            route('gente.contratos.prorrogas.update', [$colaborador, $prorroga]),
            [
                'tipo' => 'prorroga',
                'fecha_anterior' => '2026-12-31',
                'fecha_inicio' => '2027-01-01',
                'fecha_nueva' => '2028-12-31',
            ],
        )->assertRedirect();

        $this->assertSame('2028-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());

        $this->actingAs($user)
            ->delete(route('gente.contratos.prorrogas.destroy', [$colaborador, $prorroga]))
            ->assertRedirect();

        $this->assertSame('2026-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_contract_finalization_rejects_a_future_date(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_retiro_empresa' => now()->addDay()->toDateString(),
                'tipo' => 'finalizacion',
            ],
        )->assertSessionHasErrors(['fecha_retiro_empresa']);

        try {
            app(ContratoVigenciaService::class)->finalizarContrato(
                $colaborador,
                $contrato,
                now()->addDay(),
                null,
                $user->id,
            );
            $this->fail('No debe permitir finalizar un contrato con una fecha futura.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'La fecha real de finalización no puede ser futura.',
                $exception->errors()['fecha_finalizacion'][0],
            );
        }

        $this->assertSame('activo', $contrato->fresh()->estado);
        $this->assertTrue($colaborador->fresh()->is_active);
        $this->assertDatabaseCount('contrato_prorrogas', 0);
    }

    public function test_updating_a_prorroga_must_extend_its_previous_vigency(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, ['fecha_fin' => '2026-12-31']);
        $prorroga = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2027-01-31',
            'tipo' => 'prorroga',
        ]);

        $this->actingAs($user)->patch(
            route('gente.contratos.prorrogas.update', [$colaborador, $prorroga]),
            [
                'tipo' => 'prorroga',
                'fecha_anterior' => '2026-12-31',
                'fecha_nueva' => '2026-12-31',
            ],
        )->assertSessionHasErrors(['fecha_nueva']);

        $this->assertSame('2027-01-31', $prorroga->fresh()->fecha_nueva->toDateString());
    }

    public function test_creating_a_new_current_contract_keeps_only_one_active_and_syncs_copied_dates(): void
    {
        $colaborador = $this->colaboradorCompleto();
        $service = app(ContratoVigenciaService::class);
        $primero = $service->crearContratoActual($colaborador, [
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
        ]);

        $segundo = $service->crearContratoActual($colaborador, [
            'tipo_contrato' => 'Indefinido',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => null,
        ]);

        $this->assertSame('finalizado', $primero->fresh()->estado);
        $this->assertNull($primero->fresh()->fecha_finalizacion);
        $this->assertSame(0, $primero->prorrogas()->where('tipo', 'finalizacion')->count());
        $this->assertSame(1, $colaborador->contratos()->where('estado', 'activo')->count());
        $this->assertSame('2026-01-01', $colaborador->fresh()->fecha_ingreso_empresa->toDateString());
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
        $this->assertSame($segundo->id, $service->contratoActual($colaborador->fresh())?->id);
    }

    public function test_fourth_and_later_extensions_must_cover_one_full_year(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, ['fecha_fin' => '2027-03-31']);
        $colaborador->update(['fecha_retiro_empresa' => '2027-03-31']);

        foreach ([
            ['2026-12-31', '2027-01-01', '2027-01-31'],
            ['2027-01-31', '2027-02-01', '2027-02-28'],
            ['2027-02-28', '2027-03-01', '2027-03-31'],
        ] as [$anterior, $inicio, $fin]) {
            ContratoProrroga::create([
                'colaborador_id' => $colaborador->id,
                'contrato_id' => $contrato->id,
                'registrado_por' => $user->id,
                'fecha_anterior' => $anterior,
                'fecha_inicio' => $inicio,
                'fecha_nueva' => $fin,
                'tipo' => 'prorroga',
            ]);
        }

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_inicio_prorroga' => '2027-04-01',
                'fecha_retiro_empresa' => '2027-06-30',
            ],
        )->assertSessionHasErrors('fecha_retiro_empresa');

        $this->assertSame(3, $colaborador->prorrogas()->where('tipo', 'prorroga')->count());
        $this->assertSame('2027-03-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
            [
                'fecha_inicio_prorroga' => '2027-04-01',
                'fecha_retiro_empresa' => '2028-03-31',
            ],
        )->assertRedirect();

        $this->assertSame(4, $colaborador->prorrogas()->where('tipo', 'prorroga')->count());
        $this->assertSame('2028-03-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());

        $prorrogaAnual = $colaborador->prorrogas()->where('tipo', 'prorroga')->orderByDesc('id')->firstOrFail();
        $this->actingAs($user)->patch(
            route('gente.contratos.prorrogas.update', [$colaborador, $prorrogaAnual]),
            [
                'tipo' => 'prorroga',
                'fecha_anterior' => '2027-03-31',
                'fecha_inicio' => '2027-04-01',
                'fecha_nueva' => '2027-06-30',
            ],
        )->assertSessionHasErrors('fecha_nueva');
    }

    public function test_prorroga_count_restarts_for_each_contract(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2024-01-01',
            'fecha_fin' => '2024-12-31',
            'estado' => 'finalizado',
        ]);
        $contratoActual = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);
        $this->assertSame($contratoActual->id, app(ContratoVigenciaService::class)->contratoActual($colaborador->fresh())?->id);

        foreach ([
            ['2024-12-31', '2025-01-01', '2025-03-31'],
            ['2025-03-31', '2025-04-01', '2025-08-31'],
            ['2025-08-31', '2025-09-01', '2025-12-31'],
        ] as [$anterior, $inicio, $fin]) {
            $contratoAnterior->prorrogas()->create([
                'colaborador_id' => $colaborador->id,
                'registrado_por' => $user->id,
                'fecha_anterior' => $anterior,
                'fecha_inicio' => $inicio,
                'fecha_nueva' => $fin,
                'tipo' => 'prorroga',
            ]);
        }

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_inicio_prorroga' => '2027-01-01',
                'fecha_retiro_empresa' => '2027-01-31',
            ],
        )->assertRedirect()->assertSessionHasNoErrors();

        $primeraProrrogaContratoActual = $colaborador->prorrogas()->orderByDesc('id')->firstOrFail();
        $this->assertSame(
            $contratoActual->id,
            $primeraProrrogaContratoActual->contrato_id,
        );

        foreach ([
            ['2027-01-31', '2027-02-01', '2027-02-28'],
            ['2027-02-28', '2027-03-01', '2027-03-31'],
        ] as [$anterior, $inicio, $fin]) {
            $this->actingAs($user)->patch(
                route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
                ['fecha_inicio_prorroga' => $inicio, 'fecha_retiro_empresa' => $fin],
            )->assertRedirect();
        }

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
            ['fecha_inicio_prorroga' => '2027-04-01', 'fecha_retiro_empresa' => '2027-06-30'],
        )->assertSessionHasErrors('fecha_retiro_empresa');

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
            ['fecha_inicio_prorroga' => '2027-04-01', 'fecha_retiro_empresa' => '2028-03-31'],
        )->assertRedirect();

        $this->assertSame(4, $contratoActual->prorrogas()->where('tipo', 'prorroga')->count());
    }

    public function test_apprentice_contract_extensions_do_not_trigger_the_annual_rule(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Aprendiz SENA',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2028-03-31',
        ]);
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Aprendiz SENA',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);

        foreach ([
            ['2025-12-31', '2026-01-01', '2026-06-30'],
            ['2026-06-30', '2026-07-01', '2026-12-31'],
            ['2026-12-31', '2027-01-01', '2027-06-30'],
            ['2027-06-30', '2027-07-01', '2028-03-31'],
        ] as [$anterior, $inicio, $fin]) {
            $contrato->prorrogas()->create([
                'colaborador_id' => $colaborador->id,
                'registrado_por' => $user->id,
                'fecha_anterior' => $anterior,
                'fecha_inicio' => $inicio,
                'fecha_nueva' => $fin,
                'tipo' => 'prorroga',
            ]);
        }

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            ['fecha_inicio_prorroga' => '2028-04-01', 'fecha_retiro_empresa' => '2028-06-30'],
        )->assertRedirect();
    }

    public function test_new_regular_contract_starts_its_own_prorroga_count_after_apprenticeship(): void
    {
        Carbon::setTestNow('2028-03-31');

        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'OPERATIVA']);
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Aprendiz SENA',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2028-03-31',
        ]);
        $contratoAprendiz = $colaborador->contratos()->create([
            'tipo_contrato' => 'Aprendiz SENA',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);
        foreach ([
            ['2025-12-31', '2026-01-01', '2026-06-30'],
            ['2026-06-30', '2026-07-01', '2026-12-31'],
            ['2026-12-31', '2027-01-01', '2027-06-30'],
            ['2027-06-30', '2027-07-01', '2028-03-31'],
        ] as [$anterior, $inicio, $fin]) {
            $contratoAprendiz->prorrogas()->create([
                'colaborador_id' => $colaborador->id,
                'registrado_por' => $user->id,
                'fecha_anterior' => $anterior,
                'fecha_inicio' => $inicio,
                'fecha_nueva' => $fin,
                'tipo' => 'prorroga',
            ]);
        }

        app(ContratoVigenciaService::class)->finalizarContrato(
            $colaborador,
            $contratoAprendiz,
            '2028-03-31',
            registradoPor: $user->id,
        );

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => true,
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2028-03-31',
            'es_nuevo_contrato' => '1',
            'nuevo_tipo_contrato' => 'Término fijo',
            'nuevo_cargo' => 'CONDUCTOR',
            'nuevo_area' => 'OPERATIVA',
            'nuevo_fecha_inicio' => '2028-04-01',
            'nuevo_fecha_fin' => '2028-04-30',
            'cargo' => 'CONDUCTOR',
            'area' => 'OPERATIVA',
            'cargo_fecha_inicio' => '2028-04-01',
            'contratos_editados' => '[]',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $contratoNuevo = app(ContratoVigenciaService::class)->contratoActual($colaborador->fresh());

        $this->assertSame('finalizado', $contratoAprendiz->fresh()->estado);
        $this->assertNotNull($contratoNuevo);
        $this->assertSame('Término fijo', $contratoNuevo->tipo_contrato);
        $this->assertSame('2028-04-01', $contratoNuevo->fecha_inicio->toDateString());
        $this->assertSame(0, $contratoNuevo->prorrogas()->where('tipo', 'prorroga')->count());
        $this->assertSame('2028-04-01', $colaborador->fresh()->fecha_ingreso_empresa->toDateString());

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador->fresh()),
            ['fecha_inicio_prorroga' => '2028-05-01', 'fecha_retiro_empresa' => '2028-05-31'],
        )->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $contratoNuevo->prorrogas()->where('tipo', 'prorroga')->count());
    }

    public function test_editing_contract_dates_moves_its_prorrogas_by_the_same_number_of_days(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-03-31',
        ]);
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2022-01-01',
            'fecha_fin' => '2022-12-31',
            'estado' => 'finalizado',
        ]);
        $prorrogaContratoAnterior = $contratoAnterior->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2022-12-31',
            'fecha_inicio' => '2023-01-01',
            'fecha_nueva' => '2023-12-31',
            'tipo' => 'prorroga',
        ]);
        $prorroga = $contrato->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2025-12-31',
            'fecha_inicio' => '2026-01-01',
            'fecha_nueva' => '2026-03-31',
            'tipo' => 'prorroga',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-01-30',
            'es_nuevo_contrato' => '0',
            'contratos_editados' => json_encode([[
                'id' => $contrato->id,
                'tipo_contrato' => 'Término fijo',
                'fecha_inicio' => '2025-01-01',
                'fecha_fin' => '2026-01-30',
            ]]),
        ])->assertRedirect();

        $this->assertSame('2026-01-30', $contrato->fresh()->fecha_fin->toDateString());
        $this->assertSame('2026-01-30', $prorroga->fresh()->fecha_anterior->toDateString());
        $this->assertSame('2026-01-31', $prorroga->fresh()->fecha_inicio->toDateString());
        $this->assertSame('2026-04-30', $prorroga->fresh()->fecha_nueva->toDateString());
        $this->assertSame('2022-12-31', $prorrogaContratoAnterior->fresh()->fecha_anterior->toDateString());
        $this->assertSame('2023-01-01', $prorrogaContratoAnterior->fresh()->fecha_inicio->toDateString());
        $this->assertSame('2023-12-31', $prorrogaContratoAnterior->fresh()->fecha_nueva->toDateString());
        $this->assertSame('2026-04-30', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_it_stores_contract_documents_and_rejects_an_empty_upload(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);
        $documento = UploadedFile::fake()->create('contrato.pdf', 10 * 1024, 'application/pdf');

        $this->actingAs($user)->post(route('gente.contratos.documentos.store', $colaborador), [
            'contrato_id' => $contrato->id,
            'documento_contrato' => [$documento],
        ])->assertRedirect();

        $registro = $colaborador->documentos()->where('campo', 'documento_contrato')->firstOrFail();
        $this->assertSame($contrato->id, $registro->contrato_id);
        $this->assertSame('2026-01-01', $registro->fecha_documento->toDateString());
        Storage::disk('private')->assertExists($registro->path);

        $this->actingAs($user)->post(route('gente.contratos.documentos.store', $colaborador), [])
            ->assertSessionHasErrors('documentos');
    }

    public function test_reentered_collaborator_can_upload_only_to_the_active_contract(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update(['is_active' => true]);
        $contratoFinalizado = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'fecha_finalizacion' => '2025-06-30',
            'estado' => 'finalizado',
        ]);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contratoFinalizado->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2025-12-31',
            'fecha_nueva' => '2025-06-30',
            'tipo' => 'finalizacion',
        ]);
        $contratoActivo = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);

        $this->actingAs($user)->post(route('gente.contratos.documentos.store', $colaborador), [
            'contrato_id' => $contratoFinalizado->id,
            'documento_contrato' => [UploadedFile::fake()->create('historico.pdf', 100, 'application/pdf')],
        ])->assertForbidden();

        $this->actingAs($user)->post(route('gente.contratos.documentos.store', $colaborador), [
            'contrato_id' => $contratoActivo->id,
            'documento_contrato' => [UploadedFile::fake()->create('actual.pdf', 100, 'application/pdf')],
        ])->assertRedirect();

        $documento = $colaborador->documentos()->where('contrato_id', $contratoActivo->id)->firstOrFail();
        Storage::disk('private')->assertExists($documento->path);
        $this->assertSame('actual.pdf', $documento->nombre_original);
    }

    public function test_it_removes_a_contract_document_file_without_deleting_its_record(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $archivo = UploadedFile::fake()->create('contrato.pdf', 100, 'application/pdf');
        $path = $archivo->store('colaboradores/documentos', 'private');
        $documento = $colaborador->documentos()->create([
            'campo' => 'documento_contrato',
            'path' => $path,
            'nombre_original' => 'contrato.pdf',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.contratos.documentos.archivo.clear', [$colaborador, $documento]))
            ->assertRedirect()
            ->assertSessionHas('status', 'Archivo quitado correctamente.');

        $documento->refresh();
        $this->assertModelExists($documento);
        $this->assertNull($documento->path);
        $this->assertNull($documento->nombre_original);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_contract_document_uses_the_same_dates_as_its_contract_history(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);
        $path = UploadedFile::fake()->create('contrato.pdf', 100, 'application/pdf')
            ->store('colaboradores/documentos', 'private');
        $documento = $colaborador->documentos()->create([
            'contrato_id' => $contrato->id,
            'campo' => 'documento_contrato',
            'path' => $path,
            'nombre_original' => 'contrato.pdf',
            'fecha_documento' => $contrato->fecha_inicio,
        ]);

        $this->actingAs($user)->patch(
            route('gente.contratos.historial.update', [$colaborador, $contrato]),
            [
                'tipo_contrato' => 'Indefinido',
                'fecha_inicio' => '2026-02-01',
                'fecha_fin' => '2027-01-31',
            ],
        )->assertRedirect();

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.id', $contrato->id)
                ->where('colaborador.historial_contratos.0.tipo_contrato', 'Indefinido')
                ->where('colaborador.historial_contratos.0.fecha_inicio', '2026-02-01')
                ->where('colaborador.historial_contratos.0.fecha_fin', '2027-01-31')
                ->where('documentos.documento_contrato.0.contrato_id', $contrato->id)
                ->where('documentos.documento_contrato.0.path', route('gente.contratos.archivos.download', [
                    $colaborador,
                    'documento',
                    $documento,
                ]))
            );

        $this->assertSame($contrato->id, $documento->fresh()->contrato_id);
    }

    public function test_deleting_the_last_contract_removes_its_document_and_clears_current_contract_data(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
        ]);
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);
        $path = UploadedFile::fake()->create('contrato.pdf', 100, 'application/pdf')
            ->store('colaboradores/documentos', 'private');
        $documento = $colaborador->documentos()->create([
            'contrato_id' => $contrato->id,
            'campo' => 'documento_contrato',
            'path' => $path,
            'nombre_original' => 'contrato.pdf',
        ]);
        $rutaPreaviso = 'colaboradores/preavisos/preaviso.pdf';
        Storage::disk('private')->put($rutaPreaviso, 'preaviso');
        $preaviso = $contrato->preavisos()->whereNull('prorroga_id')->firstOrFail();
        $preaviso->update(['documento_path' => $rutaPreaviso]);
        $rutaProrroga = 'colaboradores/prorrogas/prorroga.pdf';
        Storage::disk('private')->put($rutaProrroga, 'prorroga');
        $prorroga = $contrato->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_inicio' => '2027-01-01',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
            'documento_path' => $rutaProrroga,
            'documento_nombre' => 'prorroga.pdf',
        ]);
        $rutaDocumentoProrroga = 'colaboradores/documentos/preaviso-prorroga.pdf';
        Storage::disk('private')->put($rutaDocumentoProrroga, 'documento preaviso');
        $documentoProrroga = $colaborador->documentos()->create([
            'contrato_id' => $contrato->id,
            'campo' => 'documento_preaviso_terminacion',
            'path' => $rutaDocumentoProrroga,
            'nombre_original' => 'preaviso-prorroga.pdf',
            'fecha_documento' => '2027-12-31',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.cantidad_prorrogas', 1)
                ->where('colaborador.historial_contratos.0.cantidad_archivos', 4)
                ->where('colaborador.cantidad_archivos_contrato_actual', 4)
            );
        $this->actingAs($user)
            ->get(route('gente.colaboradores.wizard', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('historialContratos.0.cantidad_prorrogas', 1)
                ->where('historialContratos.0.cantidad_archivos', 4)
            );

        $this->actingAs($user)
            ->delete(route('gente.contratos.historial.destroy', [$colaborador, $contrato]))
            ->assertRedirect();

        $this->assertDatabaseMissing('colaborador_contratos', ['id' => $contrato->id]);
        $this->assertDatabaseMissing('colaborador_documentos', ['id' => $documento->id]);
        $this->assertDatabaseMissing('colaborador_documentos', ['id' => $documentoProrroga->id]);
        $this->assertDatabaseMissing('contrato_prorrogas', ['id' => $prorroga->id]);
        $this->assertDatabaseMissing('preavisos', ['id' => $preaviso->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
        Storage::disk('private')->assertMissing($path);
        Storage::disk('private')->assertMissing($rutaPreaviso);
        Storage::disk('private')->assertMissing($rutaProrroga);
        Storage::disk('private')->assertMissing($rutaDocumentoProrroga);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos', [])
                ->where('documentos.documento_contrato', [])
            );

        $this->actingAs($user)
            ->get(route('gente.colaboradores.wizard', $colaborador))
            ->assertInertia(fn ($page) => $page->where('historialContratos', []));

        $contratoNuevo = app(ContratoVigenciaService::class)->crearContratoActual($colaborador, [
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
        ]);
        $this->assertDatabaseHas('colaborador_contratos', [
            'id' => $contratoNuevo->id,
            'fecha_inicio' => '2026-01-01',
        ]);
        $this->assertSame('2026-01-01', $colaborador->fresh()->fecha_ingreso_empresa->toDateString());
    }

    public function test_clearing_active_contract_start_date_permanently_deletes_the_contract_and_related_records(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        $prorroga = $contrato->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_inicio' => '2027-01-01',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ]);
        $path = 'colaboradores/documentos/preaviso-prorroga.pdf';
        Storage::disk('private')->put($path, 'documento');
        $documento = $colaborador->documentos()->create([
            'contrato_id' => $contrato->id,
            'campo' => 'documento_preaviso_terminacion',
            'path' => $path,
            'nombre_original' => 'preaviso-prorroga.pdf',
            'fecha_documento' => '2027-12-31',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.contratos.datos.update', $colaborador), [
                'fecha_ingreso_empresa' => null,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('colaborador_contratos', ['id' => $contrato->id]);
        $this->assertDatabaseMissing('contrato_prorrogas', ['id' => $prorroga->id]);
        $this->assertDatabaseMissing('colaborador_documentos', ['id' => $documento->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
        Storage::disk('private')->assertMissing($path);
    }

    public function test_clearing_active_contract_start_date_from_the_wizard_permanently_deletes_the_contract(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
        ]);
        $contrato = $this->crearContrato($colaborador);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), [
                'tipo_contrato' => 'Término fijo',
                'fecha_ingreso_empresa' => '',
                'fecha_retiro_empresa' => '2026-12-31',
                'es_nuevo_contrato' => '0',
                'contratos_editados' => json_encode([[
                    'id' => $contrato->id,
                    'tipo_contrato' => 'Término fijo',
                    'fecha_inicio' => '',
                    'fecha_fin' => '2026-12-31',
                ]]),
                'cargos_editados' => '[]',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('colaborador_contratos', ['id' => $contrato->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
    }

    public function test_only_administrators_can_delete_a_finalized_contract_but_cannot_edit_it(): void
    {
        $gente = $this->genteUser();
        Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        $finalizacion = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $admin->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2026-06-30',
            'tipo' => 'finalizacion',
        ]);
        $colaborador->update(['is_active' => false]);
        $cargo = $colaborador->cargos()->create([
            'cargo' => 'Conductor',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($admin)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.puede_editar', false)
                ->where('colaborador.historial_contratos.0.puede_eliminar', true)
                ->where('colaborador.historial_contratos.0.puede_subir_documento', false)
                ->where('colaborador.historial_cargos.0.puede_editar', false)
                ->where('colaborador.historial_cargos.0.puede_eliminar', false)
            );

        $this->actingAs($admin)
            ->patch(route('gente.colaboradores.cargos.update', [$colaborador, $cargo]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->delete(route('gente.colaboradores.cargos.destroy', [$colaborador, $cargo]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->patch(route('gente.contratos.historial.update', [$colaborador, $contrato]), [
                'fecha_inicio' => '2025-02-01',
            ])
            ->assertForbidden();

        $this->actingAs($gente)
            ->delete(route('gente.contratos.historial.destroy', [$colaborador, $contrato]))
            ->assertForbidden();

        $this->actingAs($admin)
            ->delete(route('gente.contratos.historial.destroy', [$colaborador, $contrato]))
            ->assertRedirect();

        $this->assertDatabaseMissing('colaborador_contratos', ['id' => $contrato->id]);
        $this->assertDatabaseMissing('contrato_prorrogas', ['id' => $finalizacion->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertDatabaseHas('colaborador_cargos', [
            'id' => $cargo->id,
            'cargo' => 'CONDUCTOR',
        ]);
    }

    public function test_cargos_from_finalized_contracts_stay_locked_after_reentry(): void
    {
        $this->genteUser();
        Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');
        $colaborador = $this->colaboradorCompleto();
        $contratoFinalizado = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-12-31',
            'fecha_finalizacion' => '2026-06-30',
            'estado' => 'finalizado',
        ]);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contratoFinalizado->id,
            'registrado_por' => $admin->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2026-06-30',
            'tipo' => 'finalizacion',
        ]);
        $contratoActual = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2027-01-01',
            'fecha_fin' => '2027-12-31',
        ]);
        $cargoFinalizado = $colaborador->cargos()->create([
            'cargo' => 'Conductor anterior',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-06-30',
            'estado' => 'INACTIVO',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'Conductor actual',
            'fecha_inicio' => '2027-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($admin)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_cargos.0.puede_editar', true)
                ->where('colaborador.historial_cargos.1.puede_editar', false)
                ->where('colaborador.historial_cargos.1.puede_eliminar', false)
            );

        $this->actingAs($admin)
            ->delete(route('gente.colaboradores.cargos.destroy', [$colaborador, $cargoFinalizado]))
            ->assertForbidden();

        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contratoActual->id]);
        $this->assertDatabaseHas('colaborador_cargos', ['id' => $cargoFinalizado->id]);
    }

    public function test_editing_a_cargo_rejects_an_end_date_after_its_contract_vigency(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $colaborador = $this->colaboradorCompleto();
        $this->crearContrato($colaborador);
        $cargo = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'OPERATIVA',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.cargos.update', [$colaborador, $cargo]), [
                'cargo' => 'CONDUCTOR',
                'area' => 'Operativa',
                'fecha_inicio' => '2025-01-01',
                'fecha_fin' => '2027-01-01',
                'estado' => 'ACTIVO',
            ])
            ->assertSessionHasErrors('fecha_fin');

        $this->assertNull($cargo->fresh()->fecha_fin);
    }

    public function test_cargo_history_end_date_uses_the_extended_contract_vigency(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        $contrato->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_inicio' => '2027-01-01',
            'fecha_nueva' => '2027-06-30',
            'tipo' => 'prorroga',
        ]);
        $cargo = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'OPERATIVA',
            'fecha_inicio' => '2027-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.cargos.update', [$colaborador, $cargo]), [
                'cargo' => 'CONDUCTOR',
                'area' => 'Operativa',
                'fecha_inicio' => '2027-01-01',
                'fecha_fin' => '2027-06-30',
                'estado' => 'ACTIVO',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.cargos.update', [$colaborador, $cargo]), [
                'cargo' => 'CONDUCTOR',
                'area' => 'Operativa',
                'fecha_inicio' => '2027-01-01',
                'fecha_fin' => '2027-07-01',
                'estado' => 'ACTIVO',
            ])
            ->assertSessionHasErrors('fecha_fin');

        $this->assertSame('2027-06-30', $cargo->fresh()->fecha_fin->toDateString());
    }

    public function test_editing_a_cargo_history_rejects_dates_after_contract_vigency(): void
    {
        $user = $this->genteUser();
        Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $colaborador = $this->colaboradorCompleto();
        $this->crearContrato($colaborador);
        $cargo = $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'OPERATIVA',
            'fecha_inicio' => '2025-01-01',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), [
                'cargo' => 'CONDUCTOR',
                'cargo_fecha_inicio' => '',
                'cargos_editados' => json_encode([[
                    'id' => $cargo->id,
                    'cargo' => 'CONDUCTOR',
                    'area' => 'OPERATIVA',
                    'fecha_inicio' => '2025-01-01',
                    'fecha_fin' => '2027-01-01',
                    'estado' => 'ACTIVO',
                ]]),
            ])
            ->assertSessionHasErrors('cargos_editados');

        $this->assertNull($cargo->fresh()->fecha_fin);
    }

    public function test_contract_lifecycle_actions_are_audited_with_the_actor(): void
    {
        Carbon::setTestNow('2027-12-01');

        Storage::fake('private');
        $user = $this->genteUser();
        $this->actingAs($user);
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        $preavisoContrato = $contrato->preavisos()->whereNull('prorroga_id')->firstOrFail();
        $service = app(ContratoVigenciaService::class);

        $service->actualizarContrato($colaborador, $contrato, [
            'fecha_fin' => '2026-12-30',
            'observaciones' => 'Ajuste auditado',
        ]);
        $this->assertDatabaseHas('colaborador_contrato_auditorias', [
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'usuario_id' => $user->id,
            'entidad' => 'preaviso',
            'entidad_id' => $preavisoContrato->id,
            'accion' => 'editar',
        ]);

        $prorroga = $contrato->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-30',
            'fecha_inicio' => '2026-12-31',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ]);
        $preavisoProrroga = $prorroga->preaviso()->firstOrFail();
        $preavisoProrroga->update(['fecha_hasta' => '2027-12-30']);
        $prorroga->update(['observaciones' => 'Prórroga auditada']);
        $documento = $colaborador->documentos()->create([
            'contrato_id' => $contrato->id,
            'campo' => 'documento_contrato',
            'path' => 'colaboradores/documentos/auditado.pdf',
            'nombre_original' => 'auditado.pdf',
            'fecha_documento' => '2025-01-01',
        ]);
        $documento->update(['nombre_original' => 'actualizado.pdf']);

        $service->finalizarContrato($colaborador, $contrato, '2027-12-01', 'Finalización auditada', $user->id);
        $finalizacion = $contrato->prorrogas()->where('tipo', 'finalizacion')->firstOrFail();
        $service->eliminarContrato($colaborador, $contrato);

        foreach ([
            ['contrato', $contrato->id, 'crear'],
            ['contrato', $contrato->id, 'editar'],
            ['contrato', $contrato->id, 'eliminar'],
            ['prorroga', $prorroga->id, 'crear'],
            ['prorroga', $prorroga->id, 'editar'],
            ['prorroga', $prorroga->id, 'eliminar'],
            ['prorroga', $finalizacion->id, 'finalizar'],
            ['preaviso', $preavisoContrato->id, 'crear'],
            ['preaviso', $preavisoProrroga->id, 'crear'],
            ['preaviso', $preavisoContrato->id, 'eliminar'],
            ['preaviso', $preavisoProrroga->id, 'editar'],
            ['preaviso', $preavisoProrroga->id, 'eliminar'],
            ['documento', $documento->id, 'crear'],
            ['documento', $documento->id, 'editar'],
            ['documento', $documento->id, 'eliminar'],
        ] as [$entidad, $entidadId, $accion]) {
            $this->assertDatabaseHas('colaborador_contrato_auditorias', [
                'colaborador_id' => $colaborador->id,
                'contrato_id' => null,
                'usuario_id' => $user->id,
                'entidad' => $entidad,
                'entidad_id' => $entidadId,
                'accion' => $accion,
            ]);
        }
    }

    public function test_contract_documents_are_downloaded_only_after_authorization_and_ownership_checks(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $otroColaborador = Colaborador::create([
            'cedula' => '800100201',
            'nombres' => 'Laura',
            'apellidos' => 'Gómez',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $path = 'colaboradores/documentos/contrato.pdf';
        Storage::disk('private')->put($path, 'documento confidencial');
        $documento = $colaborador->documentos()->create([
            'campo' => 'documento_contrato',
            'path' => $path,
            'nombre_original' => 'contrato.pdf',
        ]);

        $url = route('gente.contratos.archivos.download', [
            $colaborador,
            'documento',
            $documento,
        ]);

        $respuesta = $this->actingAs($user)->get($url)->assertOk();
        $this->assertStringStartsWith('inline;', $respuesta->headers->get('content-disposition'));
        $this->actingAs($user)->get(route('gente.contratos.archivos.download', [
            $otroColaborador,
            'documento',
            $documento,
        ]))->assertNotFound();

        $sinPermiso = User::factory()->create();
        $this->actingAs($sinPermiso)->get($url)->assertForbidden();
    }

    public function test_only_administrators_can_correct_historical_cargos(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);
        $cargoHistorico = $colaborador->cargos()->create([
            'cargo' => 'Auxiliar anterior',
            'fecha_inicio' => '2024-01-01',
            'fecha_fin' => '2024-12-31',
            'estado' => 'INACTIVO',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.cargos.update', [
            $colaborador,
            $cargoHistorico,
        ]))->assertForbidden();
        $this->actingAs($user)->delete(route('gente.colaboradores.cargos.destroy', [
            $colaborador,
            $cargoHistorico,
        ]))->assertForbidden();

        Role::create(['name' => 'Administrador', 'guard_name' => 'web']);
        $administrador = User::factory()->create();
        $administrador->assignRole('Administrador');

        $this->actingAs($administrador)->delete(route('gente.colaboradores.cargos.destroy', [
            $colaborador,
            $cargoHistorico,
        ]))->assertRedirect();
    }

    public function test_contract_views_use_the_server_configured_expiration_threshold(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $fechaFin = now()->startOfDay()->addDays(12)->toDateString();
        config(['gente.dias_alerta_vencimiento_contrato' => 12]);
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => now()->toDateString(),
            'fecha_retiro_empresa' => $fechaFin,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => $fechaFin,
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.index'))
            ->assertInertia(fn ($page) => $page
                ->where('colaboradores.data.0.estado_contrato', 'por_vencer')
                ->where('colaboradores.data.0.dias_para_vencimiento', 12)
            );

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.estado_contrato', 'por_vencer')
                ->where('colaborador.dias_para_vencimiento', 12)
            );
    }

    public function test_contract_show_displays_legacy_dates_when_no_contract_history_record_exists(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-03-10',
            'fecha_retiro_empresa' => '2025-12-31',
        ]);
        $actualizadoAntes = $colaborador->fresh()->updated_at->toDateTimeString();

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.id', 0)
                ->where('colaborador.historial_contratos.0.es_legacy', true)
                ->where('colaborador.historial_contratos.0.fecha_inicio', '2025-03-10')
                ->where('colaborador.historial_contratos.0.fecha_fin', '2025-12-31')
                ->where('colaborador.fecha_vencimiento_vigente', '2025-12-31')
                ->where('colaborador.historial_contratos.0.puede_editar', false)
                ->where('colaborador.historial_contratos.0.puede_eliminar', false)
            );

        $this->assertSame(0, $colaborador->contratos()->count());
        $this->assertSame($actualizadoAntes, $colaborador->fresh()->updated_at->toDateTimeString());
    }

    public function test_it_rejects_contract_documents_larger_than_ten_megabytes(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);
        $documento = UploadedFile::fake()->create('contrato.pdf', 11 * 1024, 'application/pdf');

        $this->actingAs($user)->post(route('gente.contratos.documentos.store', $colaborador), [
            'contrato_id' => $contrato->id,
            'documento_contrato' => [$documento],
        ])->assertSessionHasErrors([
            'documento_contrato.0' => 'El documento no puede superar los 10 MB.',
        ]);

        $this->assertSame(
            0,
            $colaborador->documentos()->where('campo', 'documento_contrato')->count(),
        );
        $this->assertSame([], Storage::disk('private')->allFiles('colaboradores/documentos'));
    }

    public function test_plan_padrinos_evidence_allows_25_mb_and_alerts_above_that_limit(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        $this->actingAs($user)->post(route('gente.plan-padrinos.evidencias.subir'), [
            'colaborador_id' => $colaborador->id,
            'etapa' => '7_dias',
            'evidencias' => [UploadedFile::fake()->create('evidencia.pdf', 25 * 1024, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $evidencia = ColaboradorPruebaPeriodo::where('colaborador_id', $colaborador->id)
            ->firstOrFail()
            ->evidencias()
            ->firstOrFail();
        Storage::disk('private')->assertExists($evidencia->path);

        $this->actingAs($user)->post(route('gente.plan-padrinos.evidencias.subir'), [
            'colaborador_id' => $colaborador->id,
            'etapa' => '7_dias',
            'evidencias' => [UploadedFile::fake()->create('evidencia-grande.pdf', 26 * 1024, 'application/pdf')],
        ])->assertSessionHasErrors([
            'evidencias.0' => 'Cada evidencia no puede superar los 25 MB.',
        ]);
    }

    public function test_contract_table_requires_a_type_when_registering_the_first_contract(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update(['tipo_contrato' => null]);

        $this->actingAs($user)->patch(route('gente.contratos.datos.update', $colaborador), [
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2025-12-31',
        ])->assertRedirect()->assertSessionHasErrors('tipo_contrato');

        $this->assertDatabaseMissing('colaborador_contratos', ['colaborador_id' => $colaborador->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
    }

    public function test_it_updates_the_current_contract_details_from_the_contract_table(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
            'cargo' => 'Cargo original',
            'tipo_contrato' => 'Contrato original',
        ]);

        $this->actingAs($user)->patch(route('gente.contratos.datos.update', $colaborador), [
            'fecha_ingreso_empresa' => '2018-03-04',
            'fecha_retiro_empresa' => '2019-08-09',
            'cargo' => 'CONDUCTOR',
            'tipo_contrato' => 'Contrato a término fijo',
            'is_active' => false,
        ])->assertRedirect();

        $colaborador->refresh();
        $this->assertSame('2018-03-04', $colaborador->fecha_ingreso_empresa->toDateString());
        $this->assertSame('2019-08-09', $colaborador->fecha_retiro_empresa->toDateString());
        $this->assertSame('CONDUCTOR', $colaborador->cargo);
        $this->assertSame('Contrato a término fijo', $colaborador->tipo_contrato);
        $this->assertTrue($colaborador->is_active);
        $this->assertSame('2018-03-04', $colaborador->contratos()->firstOrFail()->fecha_inicio->toDateString());
    }

    public function test_updating_the_current_contract_rejects_invalid_dates(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update(['fecha_retiro_empresa' => '2026-12-31']);

        $this->actingAs($user)->patch(route('gente.contratos.datos.update', $colaborador), [
            'fecha_retiro_empresa' => 'no-es-fecha',
        ])->assertSessionHasErrors('fecha_retiro_empresa');

        $this->assertSame('2026-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_it_stores_a_llamado_de_atencion_with_an_optional_document(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        $this->actingAs($user)->post(route('gente.colaboradores.llamados-atencion.store', $colaborador), [
            'observacion' => 'Llegó tarde a la jornada.',
            'documento' => UploadedFile::fake()->create('soporte.pdf', 100, 'application/pdf'),
        ])->assertRedirect();

        $this->assertSame(1, $colaborador->llamadosAtencion()->count());
        $llamado = $colaborador->llamadosAtencion()->first();
        $this->assertSame('Llegó tarde a la jornada.', $llamado->observacion);
        $this->assertSame($user->id, $llamado->registrado_por_id);
        $this->assertNotNull($llamado->path);
        Storage::disk('private')->assertExists($llamado->path);
    }

    public function test_llamado_de_atencion_requires_an_observacion(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        $this->actingAs($user)->post(route('gente.colaboradores.llamados-atencion.store', $colaborador), [])
            ->assertSessionHasErrors('observacion');
    }

    public function test_it_creates_a_new_entrenamiento_catalog_entry_on_the_fly(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        $this->actingAs($user)->post(route('gente.colaboradores.entrenamientos.store', $colaborador), [
            'entrenamiento_nombre' => 'Manejo defensivo',
            'fecha_registro' => '2026-02-01',
            'hora_registro' => '08:30',
        ])->assertRedirect();

        $entrenamiento = Entrenamiento::where('nombre', 'Manejo defensivo')->firstOrFail();
        $this->assertSame(1, $colaborador->entrenamientos()->count());
        $registro = $colaborador->entrenamientos()->first();
        $this->assertSame($entrenamiento->id, $registro->entrenamiento_id);
        $this->assertSame($user->id, $registro->registrado_por_id);
    }

    public function test_the_same_entrenamiento_can_be_repeated_on_a_different_date_without_overwriting_history(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $entrenamiento = Entrenamiento::create(['nombre' => 'Primeros auxilios']);

        $this->actingAs($user)->post(route('gente.colaboradores.entrenamientos.store', $colaborador), [
            'entrenamiento_id' => $entrenamiento->id,
            'fecha_registro' => '2026-01-05',
            'hora_registro' => '09:00',
        ]);

        $this->actingAs($user)->post(route('gente.colaboradores.entrenamientos.store', $colaborador), [
            'entrenamiento_id' => $entrenamiento->id,
            'fecha_registro' => '2026-02-05',
            'hora_registro' => '09:00',
        ]);

        $this->assertSame(1, Entrenamiento::where('nombre', 'Primeros auxilios')->count());
        $this->assertSame(2, $colaborador->entrenamientos()->count());
    }

    public function test_it_updates_a_contract_extension_and_syncs_the_current_date_for_the_latest_record(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2027-12-31',
        ]);
        $colaborador->update(['fecha_retiro_empresa' => '2026-12-31']);
        $prorroga = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-06-30',
            'fecha_nueva' => '2026-12-31',
            'tipo' => 'prorroga',
            'observaciones' => 'Registro original',
        ]);
        $registradoEn = $prorroga->created_at;

        $this->actingAs($user)->patch(
            route('gente.contratos.prorrogas.update', [$colaborador, $prorroga]),
            [
                'tipo' => 'prorroga',
                'fecha_anterior' => '2026-07-15',
                'fecha_nueva' => '2027-01-31',
                'observaciones' => 'Fecha corregida',
            ],
        )->assertRedirect();

        $prorroga->refresh();
        $this->assertSame('2026-07-15', $prorroga->fecha_anterior->toDateString());
        $this->assertSame('2027-01-31', $prorroga->fecha_nueva->toDateString());
        $this->assertSame('Fecha corregida', $prorroga->observaciones);
        $this->assertSame($user->id, $prorroga->registrado_por);
        $this->assertSame($registradoEn->toDateTimeString(), $prorroga->created_at->toDateTimeString());
        $this->assertSame('2027-01-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_editing_an_older_contract_extension_does_not_change_the_current_contract_date(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2027-12-31',
        ]);
        $colaborador->update(['fecha_retiro_empresa' => '2027-12-31']);
        $anterior = ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-01-01',
            'fecha_nueva' => '2026-06-30',
            'tipo' => 'prorroga',
        ]);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-06-30',
            'fecha_nueva' => '2027-12-31',
            'tipo' => 'prorroga',
        ]);

        $this->actingAs($user)->patch(
            route('gente.contratos.prorrogas.update', [$colaborador, $anterior]),
            [
                'tipo' => 'prorroga',
                'fecha_anterior' => '2025-12-01',
                'fecha_nueva' => '2026-07-15',
                'observaciones' => 'Corrección histórica',
            ],
        )->assertRedirect();

        $this->assertSame('2027-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_show_reports_certificado_status_based_on_uploaded_documents(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        $response = $this->actingAs($user)->get(route('gente.colaboradores.show', $colaborador));
        $response->assertInertia(fn ($page) => $page
            ->where('certificadosAprendizaje.escuelaPilotos', false)
            ->where('certificadosAprendizaje.brigadista', false)
        );

        $colaborador->documentos()->create([
            'campo' => 'documento_escuela_pilotos',
            'path' => 'colaboradores/documentos/escuela.pdf',
            'fecha_documento' => now()->toDateString(),
        ]);

        $response = $this->actingAs($user)->get(route('gente.colaboradores.show', $colaborador));
        $response->assertInertia(fn ($page) => $page
            ->where('certificadosAprendizaje.escuelaPilotos', true)
            ->where('certificadosAprendizaje.brigadista', false)
        );
    }

    public function test_contract_show_formats_dates_for_cargo_history(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_cargos.0.fecha_inicio', '2026-02-01')
                ->where('colaborador.historial_cargos.0.fecha_fin', '2026-12-31')
                ->where('catalogos.cargos', fn ($cargos) => $cargos->contains('CONDUCTOR'))
                ->where('catalogos.tiposContrato', fn ($tipos) => $tipos->contains('Contrato a término fijo'))
            );
    }

    public function test_contract_show_orders_contract_history_by_first_start_date(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();

        foreach ([
            ['tipo_contrato' => 'Contrato 2026', 'fecha_inicio' => '2026-01-01'],
            ['tipo_contrato' => 'Sin fecha', 'fecha_inicio' => null],
            ['tipo_contrato' => 'Contrato 2025', 'fecha_inicio' => '2025-01-01'],
        ] as $contrato) {
            $colaborador->contratos()->create($contrato);
        }

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.tipo_contrato', 'Contrato 2025')
                ->where('colaborador.historial_contratos.0.fecha_inicio', '2025-01-01')
                ->where('colaborador.historial_contratos.1.tipo_contrato', 'Contrato 2026')
                ->where('colaborador.historial_contratos.2.fecha_inicio', null)
            );
    }

    public function test_contract_cargo_history_identifies_its_numbered_extension(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2027-12-31',
        ]);
        $contrato = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2027-12-31',
        ]);

        foreach ([
            ['fecha_anterior' => '2025-12-31', 'fecha_inicio' => '2026-01-01', 'fecha_nueva' => '2026-12-31'],
            ['fecha_anterior' => '2026-12-31', 'fecha_inicio' => '2027-01-01', 'fecha_nueva' => '2027-12-31'],
        ] as $prorroga) {
            ContratoProrroga::create([
                'colaborador_id' => $colaborador->id,
                'contrato_id' => $contrato->id,
                'registrado_por' => $user->id,
                ...$prorroga,
                'tipo' => 'prorroga',
            ]);
        }

        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'fecha_inicio' => '2027-02-01',
            'fecha_fin' => '2027-12-31',
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_cargos.0.pertenece_a', 'Prórroga 2')
            );
    }

    public function test_only_an_explicitly_confirmed_finalization_marks_and_locks_the_contract(): void
    {
        $user = $this->genteUser();
        $colaborador = $this->colaboradorCompleto();
        $colaborador->update([
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
            'is_active' => false,
        ]);
        $contrato = $this->crearContrato($colaborador, [
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-12-31',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page->where('colaborador.tiene_finalizacion', false));

        $this->actingAs($user)
            ->get(route('gente.colaboradores.index'))
            ->assertInertia(fn ($page) => $page->where('colaboradores.data.0.tiene_finalizacion', false));

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            [
                'fecha_retiro_empresa' => '2026-11-30',
                'tipo' => 'finalizacion',
                'observaciones' => 'Renuncia por parte del trabajador',
            ],
        )->assertRedirect();

        $this->assertFalse($colaborador->fresh()->is_active);
        $this->assertTrue($colaborador->fresh()->tieneFinalizacionConfirmada());
        $contrato->refresh();
        $this->assertSame('2026-11-30', $contrato->fecha_finalizacion->toDateString());
        $this->assertSame('2026-12-31', $contrato->fecha_fin->toDateString());
        $this->assertSame('2026-12-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page->where('colaborador.tiene_finalizacion', true));

        $this->actingAs($user)
            ->get(route('gente.colaboradores.index'))
            ->assertInertia(fn ($page) => $page->where('colaboradores.data.0.tiene_finalizacion', true));

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', $colaborador))
            ->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $this->actingAs($user)->patch(route('gente.contratos.datos.update', $colaborador), [
            'fecha_retiro_empresa' => '2027-12-31',
        ])->assertForbidden();

        $this->actingAs($user)->patch(
            route('gente.colaboradores.prorrogar-contrato', $colaborador),
            ['fecha_retiro_empresa' => '2027-12-31'],
        )->assertForbidden();
    }

    public function test_contract_finalization_date_is_backfilled_from_one_linked_finalization_record(): void
    {
        $user = User::factory()->create();
        $colaborador = $this->colaboradorCompleto();
        $contrato = $this->crearContrato($colaborador);
        ContratoProrroga::create([
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2026-12-31',
            'fecha_nueva' => '2026-11-15',
            'tipo' => 'finalizacion',
        ]);

        $migration = require database_path(
            'migrations/2026_12_04_160000_add_fecha_finalizacion_and_soft_deletes_to_contract_tables.php',
        );
        $migration->up();

        $this->assertSame('2026-11-15', $contrato->fresh()->fecha_finalizacion->toDateString());
    }

    public function test_administrator_and_contracts_role_can_finalize_an_active_contract(): void
    {
        $this->genteUser();
        Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Contratos', 'guard_name' => 'web']);

        foreach (['Administrador', 'Contratos'] as $index => $roleName) {
            $user = User::factory()->create();
            $user->assignRole($roleName);
            $colaborador = Colaborador::create([
                'cedula' => (string) (950100300 + $index),
                'nombres' => 'Finalización',
                'apellidos' => $roleName,
                'is_active' => true,
                'estado_registro' => 'completo',
                'wizard_step' => 4,
            ]);
            $contrato = $this->crearContrato($colaborador);

            $this->actingAs($user)
                ->patch(route('gente.colaboradores.prorrogar-contrato', $colaborador), [
                    'fecha_retiro_empresa' => '2026-11-30',
                    'tipo' => 'finalizacion',
                ])
                ->assertRedirect()
                ->assertSessionHasNoErrors();

            $this->assertFalse($colaborador->fresh()->is_active);
            $this->assertSame('finalizado', $contrato->fresh()->estado);
        }
    }
}
