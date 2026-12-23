<?php

namespace Tests\Feature\Gente;

use App\Models\Seguridad\Colaborador;
use App\Models\Gente\Cargo;
use App\Models\Gente\OpcionCatalogo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ColaboradorWizardTest extends TestCase
{
    use RefreshDatabase;

    private function asociarCargo(string $nombre, string $area): void
    {
        Cargo::query()->updateOrCreate(['nombre' => $nombre], ['area' => $area]);
    }

    private function genteUser(): User
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        return $user;
    }

    public function test_full_wizard_flow_creates_a_complete_colaborador_with_cargo_history(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $this->asociarCargo('SUPERVISOR DE ÁREA', 'Administrativa');
        $perfil = OpcionCatalogo::create([
            'categoria' => 'perfil_colaborador',
            'nombre' => 'PERFIL DE PRUEBA',
            'es_personalizado' => true,
        ]);

        // Paso 1: crea el borrador.
        $response = $this->actingAs($user)->post(route('gente.colaboradores.store'), [
            'cedula' => '900100200',
            'nombres' => 'Ana',
            'apellidos' => 'Torres',
            'tipo_documento' => 'Cédula de ciudadanía',
            'eps' => 'SANITAS',
            'arl' => 'ARL SURA',
        ]);

        $colaborador = Colaborador::where('cedula', '900100200')->firstOrFail();
        $response->assertRedirect(route('gente.colaboradores.wizard', $colaborador));
        $this->assertSame('borrador', $colaborador->estado_registro);
        $this->assertSame(1, $colaborador->wizard_step);
        $this->actingAs($user)
            ->get(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 3]))
            ->assertInertia(fn ($page) => $page
                ->where('catalogos.perfilOpciones.0', $perfil->nombre)
                ->where('colaborador.perfil_configuracion', null));

        // Paso 2.
        $this->actingAs($user)->patch(route('gente.colaboradores.paso2.update', $colaborador), [
            '_method' => 'PATCH',
            'tiene_experiencia' => 'no',
            'experiencia_terreno_plano' => 'no',
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 3]));

        $colaborador->refresh();
        $this->assertSame(2, $colaborador->wizard_step);

        // Paso 3: primera asignación de cargo.
        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'cargo_fecha_inicio' => '2026-01-01',
            'centro' => 'UC',
            'perfil_configuracion' => $perfil->nombre,
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));

        $colaborador->refresh();
        $this->assertSame('CONDUCTOR', $colaborador->cargo);
        $this->assertSame($perfil->nombre, $colaborador->perfil_configuracion);
        $this->assertSame(3, $colaborador->wizard_step);
        $this->assertCount(1, $colaborador->cargos);
        $this->assertSame('CONDUCTOR', $colaborador->cargoActual->cargo);
        $this->assertSame('ACTIVO', $colaborador->cargoActual->estado);

        // Vuelve al Paso 3 y cambia de cargo: debe cerrar el anterior y abrir uno nuevo.
        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'area' => 'Administrativa',
            'cargo' => 'SUPERVISOR DE ÁREA',
            'cargo_fecha_inicio' => '2026-02-01',
            'centro' => 'UC',
        ]);

        $colaborador->refresh();
        $historial = $colaborador->cargos()->orderBy('fecha_inicio')->get();
        $this->assertCount(2, $historial);
        $this->assertSame('CONDUCTOR', $historial[0]->cargo);
        $this->assertSame('INACTIVO', $historial[0]->estado);
        $this->assertSame('2026-01-31', $historial[0]->fecha_fin->toDateString());
        $this->assertSame('SUPERVISOR DE ÁREA', $historial[1]->cargo);
        $this->assertSame('ACTIVO', $historial[1]->estado);
        $this->assertSame('SUPERVISOR DE ÁREA', $colaborador->cargo);

        // Paso 4: completa el registro.
        $this->actingAs($user)->patch(route('gente.colaboradores.paso4.update', $colaborador), [
            'es_padrino' => 'no_aplica',
        ])->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $colaborador->refresh();
        $this->assertSame('completo', $colaborador->estado_registro);
        $this->assertSame(4, $colaborador->wizard_step);
    }

    public function test_draft_colaboradores_are_excluded_from_the_default_index_listing(): void
    {
        $user = $this->genteUser();

        $this->actingAs($user)->post(route('gente.colaboradores.store'), [
            'cedula' => '900100201',
            'nombres' => 'Borrador',
            'apellidos' => 'Sin Terminar',
            'tipo_documento' => 'Cédula de ciudadanía',
        ]);

        $response = $this->actingAs($user)->get(route('gente.colaboradores.index'));

        $response->assertInertia(fn ($page) => $page
            ->where('colaboradores.data', [])
            ->where('borradoresCount', 1)
        );
    }

    public function test_editing_a_complete_colaborador_opens_the_wizard_on_paso_1_with_linkable_users(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100202',
            'nombres' => 'Marta',
            'apellidos' => 'Ríos',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $response = $this->actingAs($user)->get(route('gente.colaboradores.edit', $colaborador));

        $response->assertInertia(fn ($page) => $page
            ->component('gente/colaboradores/wizard/index')
            ->where('currentStep', 1)
            ->has('usuarios')
        );
    }

    public function test_normal_paso3_edit_does_not_create_a_contract_for_legacy_contract_data(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100222',
            'nombres' => 'Edición',
            'apellidos' => 'Normal',
            'cargo' => 'CONDUCTOR',
            'tipo_contrato' => 'Término fijo',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => true,
            'es_nuevo_contrato' => '0',
            'cargo' => 'CONDUCTOR',
        ])->assertRedirect();

        $this->assertSame(0, $colaborador->contratos()->count());
        $this->assertSame('Término fijo', $colaborador->fresh()->tipo_contrato);
    }

    public function test_first_contract_dates_require_a_type_before_they_can_be_saved(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100227',
            'nombres' => 'Fechas',
            'apellidos' => 'Sin tipo',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'es_nuevo_contrato' => '0',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2025-12-31',
        ])->assertRedirect()->assertSessionHasErrors('tipo_contrato');

        $this->assertDatabaseMissing('colaborador_contratos', ['colaborador_id' => $colaborador->id]);
        $this->assertNull($colaborador->fresh()->fecha_ingreso_empresa);
        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
    }

    public function test_adding_a_contract_after_deleting_the_last_one_makes_it_visible_in_contract_history(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $colaborador = Colaborador::create([
            'cedula' => '900100226',
            'nombres' => 'Contrato',
            'apellidos' => 'Reagregado',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2025-12-31',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.contratos.historial.destroy', [$colaborador, $contratoAnterior]))
            ->assertRedirect();

        $fechaInicio = now()->addDay()->toDateString();
        $fechaFin = now()->addMonths(6)->toDateString();

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'es_nuevo_contrato' => '0',
            'tipo_contrato' => 'Indefinido',
            'fecha_ingreso_empresa' => $fechaInicio,
            'fecha_retiro_empresa' => $fechaFin,
            'area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'cargo_fecha_inicio' => $fechaInicio,
            'redirect_to' => 'contratos',
        ])->assertRedirect(route('gente.contratos.show', $colaborador));

        $this->assertDatabaseHas('colaborador_contratos', [
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'Indefinido',
            'fecha_inicio' => $fechaInicio,
            'fecha_fin' => $fechaFin,
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->get(route('gente.contratos.show', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where('colaborador.historial_contratos.0.tipo_contrato', 'Indefinido')
                ->where('colaborador.historial_contratos.0.fecha_inicio', $fechaInicio)
                ->where('colaborador.historial_contratos.0.fecha_fin', $fechaFin)
            );
    }

    public function test_finalizing_requires_the_real_finalization_date(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100223',
            'nombres' => 'Cambio',
            'apellidos' => 'Estado',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => false,
        ])->assertSessionHasErrors(['fecha_finalizacion']);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => false,
            'fecha_finalizacion' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors(['fecha_finalizacion']);

        $this->assertTrue($colaborador->fresh()->is_active);
        $this->assertSame(1, $colaborador->contratos()->count());
    }

    public function test_status_toggle_redirects_to_paso3_without_changing_state_directly(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100227',
            'nombres' => 'Cambio',
            'apellidos' => 'Guiado',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.toggle-activo', $colaborador))
            ->assertRedirect(route('gente.colaboradores.edit', [
                'colaborador' => $colaborador,
                'paso' => 3,
                'estado_solicitado' => false,
            ]));

        $this->assertTrue($colaborador->fresh()->is_active);

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', [
                'colaborador' => $colaborador,
                'paso' => 3,
                'estado_solicitado' => false,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('currentStep', 3)
                ->where('estadoSolicitado', false)
            );
    }

    public function test_deactivating_stores_the_real_date_without_replacing_contract_expiry(): void
    {
        $user = $this->genteUser();
        $inicioAnterior = now()->subYear()->toDateString();
        $finAnterior = now()->subDays(2)->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '900100224',
            'nombres' => 'Cambio',
            'apellidos' => 'Con datos',
            'cargo' => 'CONDUCTOR',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => $inicioAnterior,
            'fecha_retiro_empresa' => $finAnterior,
            'area' => 'Operativa',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => $inicioAnterior,
            'fecha_fin' => $finAnterior,
            'estado' => 'activo',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => $inicioAnterior,
            'estado' => 'ACTIVO',
        ]);
        $fechaFinalizacion = now()->subDay()->toDateString();

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => false,
            'fecha_finalizacion' => $fechaFinalizacion,
        ])->assertRedirect();

        $colaborador->refresh();
        $this->assertFalse($colaborador->is_active);
        $contrato = $colaborador->contratos()->latest('id')->firstOrFail();
        $cargo = $colaborador->cargos()->latest('id')->firstOrFail();
        $this->assertSame('finalizado', $contrato->estado);
        $this->assertSame($fechaFinalizacion, $contrato->fecha_finalizacion->toDateString());
        $this->assertSame($finAnterior, $contrato->fecha_fin->toDateString());
        $this->assertSame('CONDUCTOR', $cargo->cargo);
        $this->assertSame('INACTIVO', $cargo->estado);
        $this->assertSame($fechaFinalizacion, $cargo->fecha_fin->toDateString());
        $this->assertFalse($colaborador->activacionHistorial()->latest('id')->firstOrFail()->is_active);
    }

    public function test_reactivating_creates_a_new_contract_and_cargo_and_syncs_the_linked_user(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $cuenta = User::factory()->create(['is_active' => false]);
        $fechaInicio = now()->addDay()->toDateString();
        $fechaFin = now()->addMonths(6)->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '900100225',
            'nombres' => 'Reactivación',
            'apellidos' => 'Con datos',
            'user_id' => $cuenta->id,
            'cargo' => 'CONDUCTOR',
            'is_active' => false,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $fechaFinalizacionAnterior = now()->subDay()->toDateString();
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'fecha_fin' => now()->addDays(10)->toDateString(),
            'fecha_finalizacion' => $fechaFinalizacionAnterior,
            'estado' => 'finalizado',
        ]);
        $colaborador->prorrogas()->create([
            'contrato_id' => $contratoAnterior->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => $fechaFinalizacionAnterior,
            'fecha_nueva' => $fechaFinalizacionAnterior,
            'tipo' => 'finalizacion',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'fecha_fin' => now()->subDay()->toDateString(),
            'estado' => 'INACTIVO',
        ]);

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', [
                'colaborador' => $colaborador,
                'paso' => 3,
                'estado_solicitado' => true,
            ]))
            ->assertInertia(fn ($page) => $page
                ->component('gente/colaboradores/wizard/index')
                ->where('currentStep', 3)
                ->where('esReingreso', true)
                ->where('fechaLimiteNuevoContrato', $fechaFinalizacionAnterior)
            );

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => true,
            'es_nuevo_contrato' => '1',
            'nuevo_tipo_contrato' => 'Término fijo',
            'nuevo_fecha_inicio' => $fechaInicio,
            'nuevo_fecha_fin' => $fechaFin,
            'nuevo_cargo' => 'CONDUCTOR',
            'nuevo_area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'cargo_fecha_inicio' => $fechaInicio,
        ])->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $this->assertTrue($colaborador->fresh()->is_active);
        $this->assertTrue($cuenta->fresh()->is_active);
        $this->assertSame('activo', $colaborador->contratos()->reorder()->latest('id')->firstOrFail()->estado);
        $this->assertSame('ACTIVO', $colaborador->cargos()->latest('id')->firstOrFail()->estado);
        $this->assertTrue($colaborador->activacionHistorial()->latest('id')->firstOrFail()->is_active);
    }

    public function test_reentry_contract_must_start_after_the_previous_real_finalization(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $fechaFinalizacion = now()->subDay()->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '900100228',
            'nombres' => 'Reingreso',
            'apellidos' => 'Fecha',
            'is_active' => false,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'fecha_fin' => $fechaFinalizacion,
            'fecha_finalizacion' => $fechaFinalizacion,
            'estado' => 'finalizado',
        ]);
        $colaborador->prorrogas()->create([
            'contrato_id' => $contratoAnterior->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => $fechaFinalizacion,
            'fecha_nueva' => $fechaFinalizacion,
            'tipo' => 'finalizacion',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => true,
            'es_nuevo_contrato' => '1',
            'nuevo_tipo_contrato' => 'Término fijo',
            'nuevo_fecha_inicio' => $fechaFinalizacion,
            'nuevo_fecha_fin' => now()->addMonths(6)->toDateString(),
            'nuevo_cargo' => 'CONDUCTOR',
            'nuevo_area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'cargo_fecha_inicio' => $fechaFinalizacion,
        ])->assertSessionHasErrors(['nuevo_fecha_inicio']);

        $this->assertFalse($colaborador->fresh()->is_active);
        $this->assertSame(1, $colaborador->contratos()->count());
    }

    public function test_reentry_can_use_contract_expiry_when_there_is_no_real_finalization(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $fechaFinAnterior = now()->subDay()->toDateString();
        $fechaInicioNuevo = now()->toDateString();
        $fechaFinNuevo = now()->addMonths(6)->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '900100229',
            'nombres' => 'Reingreso',
            'apellidos' => 'Sin finalización real',
            'cargo' => 'CONDUCTOR',
            'is_active' => false,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'fecha_fin' => $fechaFinAnterior,
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.toggle-activo', $colaborador))
            ->assertRedirect(route('gente.colaboradores.edit', [
                'colaborador' => $colaborador,
                'paso' => 3,
                'estado_solicitado' => true,
            ]));

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', [
                'colaborador' => $colaborador,
                'paso' => 3,
                'estado_solicitado' => true,
            ]))
            ->assertInertia(fn ($page) => $page
                ->where('esReingreso', true)
                ->where('fechaLimiteNuevoContrato', $fechaFinAnterior)
            );

        $datosNuevoContrato = [
            'is_active' => true,
            'es_nuevo_contrato' => '1',
            'nuevo_tipo_contrato' => 'Término fijo',
            'nuevo_fecha_inicio' => $fechaFinAnterior,
            'nuevo_fecha_fin' => $fechaFinNuevo,
            'nuevo_cargo' => 'CONDUCTOR',
            'nuevo_area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'cargo_fecha_inicio' => $fechaFinAnterior,
        ];

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), $datosNuevoContrato)
            ->assertSessionHasErrors(['nuevo_fecha_inicio']);

        $datosNuevoContrato['nuevo_fecha_inicio'] = $fechaInicioNuevo;
        $datosNuevoContrato['cargo_fecha_inicio'] = $fechaInicioNuevo;

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), $datosNuevoContrato)
            ->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $contratoAnterior->refresh();
        $this->assertSame('finalizado', $contratoAnterior->estado);
        $this->assertNull($contratoAnterior->fecha_finalizacion);
        $this->assertSame(0, $colaborador->prorrogas()->where('tipo', 'finalizacion')->count());
        $this->assertSame('activo', $colaborador->contratos()->where('estado', 'activo')->sole()->estado);
    }

    public function test_reentry_uses_contract_expiry_if_real_finalization_happened_after_expiry(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $fechaFinContrato = now()->subDays(5)->toDateString();
        $fechaFinalizacion = now()->subDays(3)->toDateString();
        $fechaInicioNuevo = now()->subDays(4)->toDateString();
        $colaborador = Colaborador::create([
            'cedula' => '900100230',
            'nombres' => 'Reingreso',
            'apellidos' => 'Finalización posterior',
            'cargo' => 'CONDUCTOR',
            'is_active' => false,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $contratoAnterior = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'fecha_fin' => $fechaFinContrato,
            'fecha_finalizacion' => $fechaFinalizacion,
            'estado' => 'finalizado',
        ]);
        $colaborador->prorrogas()->create([
            'contrato_id' => $contratoAnterior->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => $fechaFinContrato,
            'fecha_nueva' => $fechaFinalizacion,
            'tipo' => 'finalizacion',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'is_active' => true,
            'es_nuevo_contrato' => '1',
            'nuevo_tipo_contrato' => 'Término fijo',
            'nuevo_fecha_inicio' => $fechaInicioNuevo,
            'nuevo_fecha_fin' => now()->addMonths(6)->toDateString(),
            'nuevo_cargo' => 'CONDUCTOR',
            'nuevo_area' => 'Operativa',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'cargo_fecha_inicio' => $fechaInicioNuevo,
        ])->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $this->assertSame(
            $fechaInicioNuevo,
            $colaborador->contratos()->where('estado', 'activo')->sole()->fecha_inicio->toDateString(),
        );
    }

    public function test_wizard_sorts_contract_history_by_start_date_and_keeps_each_contract_dates(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100212',
            'nombres' => 'Contrato',
            'apellidos' => 'Histórico',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-03-31',
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2022-01-01',
            'fecha_fin' => '2022-12-31',
            'estado' => 'finalizado',
        ]);

        $response = $this->actingAs($user)->get(route('gente.colaboradores.wizard', [
            'colaborador' => $colaborador,
            'paso' => 3,
        ]));

        $response->assertInertia(fn ($page) => $page
            ->where('historialContratos.0.fecha_inicio', '2022-01-01')
            ->where('historialContratos.0.fecha_fin', '2022-12-31')
            ->where('historialContratos.1.fecha_inicio', '2025-01-01')
            ->where('historialContratos.1.fecha_fin', '2025-12-31')
        );
    }

    public function test_regular_users_cannot_edit_first_contract_dates_in_history(): void
    {
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100213',
            'nombres' => 'Contrato',
            'apellidos' => 'Vigente',
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2025-01-01',
            'fecha_retiro_empresa' => '2026-03-31',
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $primerContrato = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2022-01-01',
            'fecha_fin' => '2022-12-31',
            'estado' => 'finalizado',
        ]);
        $contratoActual = $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2025-12-31',
            'estado' => 'activo',
        ]);
        $contratoActual->prorrogas()->create([
            'colaborador_id' => $colaborador->id,
            'registrado_por' => $user->id,
            'fecha_anterior' => '2025-12-31',
            'fecha_inicio' => '2026-01-01',
            'fecha_nueva' => '2026-03-31',
            'tipo' => 'prorroga',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'tipo_contrato' => 'Término fijo',
            'fecha_ingreso_empresa' => '2022-01-01',
            'fecha_retiro_empresa' => '2022-11-30',
            'contratos_editados' => json_encode([[
                'id' => $primerContrato->id,
                'tipo_contrato' => 'Término fijo',
                'fecha_inicio' => '2022-01-01',
                'fecha_fin' => '2022-11-30',
            ]]),
        ])->assertForbidden();

        $this->assertSame('2022-12-31', $primerContrato->fresh()->fecha_fin->toDateString());
        $this->assertSame('2025-01-01', $contratoActual->fresh()->fecha_inicio->toDateString());
        $this->assertSame('2025-12-31', $contratoActual->fresh()->fecha_fin->toDateString());
        $this->assertSame('2026-03-31', $colaborador->fresh()->fecha_retiro_empresa->toDateString());
    }

    public function test_paso1_update_can_change_the_linked_user(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100203',
            'nombres' => 'Pedro',
            'apellidos' => 'Gómez',
            'estado_registro' => 'borrador',
            'wizard_step' => 0,
        ]);

        $cuenta = User::factory()->create();

        $this->actingAs($user)->patch(route('gente.colaboradores.paso1.update', $colaborador), [
            'cedula' => '900100203',
            'nombres' => 'Pedro',
            'apellidos' => 'Gómez',
            'tipo_documento' => 'Cédula de ciudadanía',
            'user_id' => $cuenta->id,
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 2]));

        $this->assertSame($cuenta->id, $colaborador->fresh()->user_id);
    }

    public function test_paso1_update_preserves_the_existing_photo_when_no_new_file_is_uploaded(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100204',
            'nombres' => 'Laura',
            'apellidos' => 'Vega',
            'estado_registro' => 'borrador',
            'wizard_step' => 0,
            'imagen' => 'colaboradores/foto-existente.jpg',
        ]);

        // Inertia siempre envía todos los campos del formulario, incluido
        // 'imagen' vacío cuando no se eligió una foto nueva.
        $this->actingAs($user)->patch(route('gente.colaboradores.paso1.update', $colaborador), [
            'cedula' => '900100204',
            'nombres' => 'Laura',
            'apellidos' => 'Vega',
            'tipo_documento' => 'Cédula de ciudadanía',
            'imagen' => '',
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 2]));

        $this->assertSame('colaboradores/foto-existente.jpg', $colaborador->fresh()->imagen);
    }

    public function test_paso3_update_does_not_fail_when_resubmitting_unchanged_past_dates(): void
    {
        $user = $this->genteUser();

        $desde = now()->subYears(3)->toDateString();
        $hasta = now()->subYears(3)->addMonths(5)->toDateString();

        $colaborador = Colaborador::create([
            'cedula' => '900100205',
            'nombres' => 'Mario',
            'apellidos' => 'Ruiz',
            'estado_registro' => 'borrador',
            'wizard_step' => 2,
            'contrato_fecha_desde' => $desde,
            'contrato_fecha_hasta' => $hasta,
            'vacaciones_aplica' => 'aplica',
            'vacaciones_fecha_desde' => $desde,
            'vacaciones_fecha_hasta' => $hasta,
            'vacaciones_pagadas_fecha_desde' => $desde,
            'vacaciones_pagadas_fecha_hasta' => $hasta,
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'contrato_fecha_desde' => $desde,
            'contrato_fecha_hasta' => $hasta,
            'vacaciones_aplica' => 'aplica',
            'vacaciones_fecha_desde' => $desde,
            'vacaciones_fecha_hasta' => $hasta,
            'vacaciones_pagadas_fecha_desde' => $desde,
            'vacaciones_pagadas_fecha_hasta' => $hasta,
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));

        $this->assertSame(3, $colaborador->fresh()->wizard_step);
    }

    public function test_wizard_page_serves_dates_as_plain_dates_and_resubmitting_them_unchanged_advances_the_step(): void
    {
        $user = $this->genteUser();

        $desde = now()->subYears(3)->toDateString();
        $hasta = now()->subYears(3)->addMonths(5)->toDateString();

        $colaborador = Colaborador::create([
            'cedula' => '900100207',
            'nombres' => 'Elena',
            'apellidos' => 'Prieto',
            'estado_registro' => 'borrador',
            'wizard_step' => 2,
            'cargo' => 'CONDUCTOR',
            'contrato_fecha_desde' => $desde,
            'contrato_fecha_hasta' => $hasta,
            'vacaciones_aplica' => 'aplica',
            'vacaciones_fecha_desde' => $desde,
            'vacaciones_fecha_hasta' => $hasta,
            'vacaciones_pagadas_fecha_desde' => $desde,
            'vacaciones_pagadas_fecha_hasta' => $hasta,
        ]);
        // Igual que cualquier colaborador con un cargo ya asignado (lo normal
        // al editar): tiene un registro de historial de cargos activo.
        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'fecha_inicio' => $desde,
            'estado' => 'ACTIVO',
        ]);

        // Lo que el navegador realmente recibe y volvería a enviar tal cual,
        // sin que el usuario toque nada — no un valor sintético del test.
        $wizardResponse = $this->actingAs($user)->get(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 3]));
        $props = $wizardResponse->viewData('page')['props'];

        $this->assertSame($hasta, $props['colaborador']['contrato_fecha_hasta']);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            // El formulario siempre envía 'cargo' (aunque no cambie) y
            // 'cargo_fecha_inicio' vacío cuando el cargo no se está cambiando.
            'cargo' => $props['colaborador']['cargo'],
            'cargo_fecha_inicio' => '',
            'contrato_fecha_desde' => $props['colaborador']['contrato_fecha_desde'],
            'contrato_fecha_hasta' => $props['colaborador']['contrato_fecha_hasta'],
            'vacaciones_aplica' => $props['colaborador']['vacaciones_aplica'],
            'vacaciones_fecha_desde' => $props['colaborador']['vacaciones_fecha_desde'],
            'vacaciones_fecha_hasta' => $props['colaborador']['vacaciones_fecha_hasta'],
            'vacaciones_pagadas_fecha_desde' => $props['colaborador']['vacaciones_pagadas_fecha_desde'],
            'vacaciones_pagadas_fecha_hasta' => $props['colaborador']['vacaciones_pagadas_fecha_hasta'],
        ])->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));
    }

    public function test_paso3_requires_a_contract_start_before_saving_an_end_date(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100206',
            'nombres' => 'Nora',
            'apellidos' => 'Salas',
            'estado_registro' => 'borrador',
            'wizard_step' => 2,
        ]);

        $fechaRetiro = now()->subDay()->toDateString();

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'tipo_contrato' => 'Término fijo',
            'fecha_retiro_empresa' => $fechaRetiro,
        ])->assertSessionHasErrors('fecha_ingreso_empresa');

        $this->assertNull($colaborador->fresh()->fecha_retiro_empresa);
        $this->assertSame(0, $colaborador->contratos()->count());
    }

    public function test_paso3_update_accepts_a_cargo_change_without_a_start_date(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('SUPERVISOR DE ÁREA', 'Operativa');

        $colaborador = Colaborador::create([
            'cedula' => '900100208',
            'nombres' => 'Tomas',
            'apellidos' => 'León',
            'estado_registro' => 'borrador',
            'wizard_step' => 2,
            'cargo' => 'CONDUCTOR',
        ]);
        $colaborador->cargos()->create([
            'cargo' => 'CONDUCTOR',
            'fecha_inicio' => now()->subYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            'cargo' => 'SUPERVISOR DE ÁREA',
            'area' => 'Operativa',
            'cargo_fecha_inicio' => '',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));

        $this->assertSame('SUPERVISOR DE ÁREA', $colaborador->fresh()->cargo);
        $this->assertSame('SUPERVISOR DE ÁREA', $colaborador->cargoActual->fresh()->cargo);
        $this->assertSame('OPERATIVA', $colaborador->cargoActual->fresh()->area);
        $this->assertSame(1, $colaborador->cargos()->count());
    }

    /**
     * Regresión: casi toda la base real de colaboradores no tiene ninguna
     * fila en `colaborador_cargos` (ej. los cargados por Excel, que escriben
     * `colaboradores.cargo` directamente sin pasar por el wizard). Antes de
     * este fix, resubmitir el paso 3 sin tocar el cargo comparaba contra
     * `cargoActual` (null para estos casos) en vez de contra el cargo ya
     * guardado, así que exigía `cargo_fecha_inicio` como si el usuario
     * hubiera cambiado de cargo sin haberlo hecho, bloqueando el paso 3 para
     * casi cualquier colaborador real.
     */
    public function test_paso3_update_does_not_require_start_date_when_cargo_is_unchanged_and_has_no_history(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100209',
            'nombres' => 'Import',
            'apellidos' => 'Sinhistorial',
            'estado_registro' => 'completo',
            'wizard_step' => 4,
            'cargo' => 'CONDUCTOR',
        ]);
        $this->assertNull($colaborador->cargoActual);

        $response = $this->actingAs($user)->patch(route('gente.colaboradores.paso3.update', $colaborador), [
            // El formulario siempre envía 'cargo' aunque el usuario no lo
            // haya tocado, y 'cargo_fecha_inicio' vacío cuando no cambia.
            'cargo' => 'CONDUCTOR',
            'cargo_fecha_inicio' => '',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));
        $this->assertNull($colaborador->fresh()->cargoActual);
    }

    public function test_paso3_can_register_date_and_profile_for_an_existing_legacy_cargo(): void
    {
        $user = $this->genteUser();
        $this->asociarCargo('CONDUCTOR', 'Operativa');
        $colaborador = Colaborador::create([
            'cedula' => '900100211',
            'nombres' => 'Cargo',
            'apellidos' => 'Legado',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_ingreso_empresa' => '2026-01-01',
            'fecha_retiro_empresa' => '2026-12-31',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $colaborador->contratos()->create([
            'tipo_contrato' => 'Término fijo',
            'fecha_inicio' => '2025-01-01',
            'fecha_fin' => '2026-12-31',
            'estado' => 'activo',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.colaboradores.paso3.update', $colaborador), [
                'cargo' => 'CONDUCTOR',
                'area' => 'Operativa',
                'perfil_nombre' => 'Perfil conductor',
                'perfil' => 'Conducir y cuidar el vehículo asignado.',
                'cargo_fecha_inicio' => '2026-02-01',
                'registrar_cargo_inicial' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]));

        $cargo = $colaborador->cargos()->firstOrFail();
        $this->assertSame('CONDUCTOR', $cargo->cargo);
        $this->assertSame('OPERATIVA', $cargo->area);
        $this->assertSame('Perfil conductor', $cargo->perfil_nombre);
        $this->assertSame('Conducir y cuidar el vehículo asignado.', $cargo->perfil);
        $this->assertSame('2026-02-01', $cargo->fecha_inicio->toDateString());
        $this->assertSame('ACTIVO', $cargo->estado);
    }

    /**
     * Confirma la clave exacta que Laravel usa para un archivo rechazado
     * dentro de un campo de arreglo (`campo.0`, no `campo`) — es la clave que
     * el frontend tiene que saber leer (ver `errorDeArchivo()` en
     * resources/js/pages/gente/colaboradores/wizard/utils.ts) para poder
     * mostrarle el error al usuario en vez de fallar en silencio.
     */
    public function test_paso4_update_rejects_an_invalid_file_with_an_array_indexed_error_key(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100210',
            'nombres' => 'Paso',
            'apellidos' => 'Cuatro',
            'estado_registro' => 'borrador',
            'wizard_step' => 3,
        ]);

        $response = $this->actingAs($user)->patch(route('gente.colaboradores.paso4.update', $colaborador), [
            'es_padrino' => 'no_aplica',
            'documento_cedula' => [UploadedFile::fake()->create('foto.exe', 100)],
        ]);

        $response->assertSessionHasErrors('documento_cedula.0');
        $this->assertSame('borrador', $colaborador->fresh()->estado_registro);
    }

    public function test_paso4_does_not_revalidate_legacy_padrino_values_when_saving_documents(): void
    {
        $user = $this->genteUser();

        $colaborador = Colaborador::create([
            'cedula' => '900100211',
            'nombres' => 'Padrino',
            'apellidos' => 'Legado',
            'estado_registro' => 'borrador',
            'wizard_step' => 3,
            'es_padrino' => '1',
            'tipo_padrino' => 'Apadrinado',
        ]);

        $this->actingAs($user)->patch(route('gente.colaboradores.paso4.update', $colaborador), [
            'es_padrino' => '1',
            'tipo_padrino' => 'Apadrinado',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('gente.colaboradores.show', $colaborador));

        $this->assertSame('1', $colaborador->fresh()->es_padrino);
        $this->assertSame('Apadrinado', $colaborador->fresh()->tipo_padrino);
    }

    public function test_eliminar_documento_del_colaborador_borra_registro_y_archivo_y_solo_permite_su_propietario(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100212',
            'nombres' => 'Archivo',
            'apellidos' => 'Propio',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $otroColaborador = Colaborador::create([
            'cedula' => '900100213',
            'nombres' => 'Otro',
            'apellidos' => 'Colaborador',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $path = 'colaboradores/documentos/cedula.pdf';
        Storage::disk('private')->put($path, 'contenido');
        $documento = $colaborador->documentos()->create([
            'campo' => 'documento_cedula',
            'path' => $path,
        ]);

        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where(
                    'colaborador.documento_cedula.0.deleteUrl',
                    route('gente.colaboradores.documentos.destroy', [
                        'colaborador' => $colaborador,
                        'documento' => $documento->id,
                    ]),
                ));

        $this->actingAs($user)
            ->delete(route('gente.colaboradores.documentos.destroy', [
                'colaborador' => $otroColaborador,
                'documento' => $documento->id,
            ]))
            ->assertNotFound();

        $this->assertModelExists($documento);
        Storage::disk('private')->assertExists($path);

        $this->actingAs($user)
            ->delete(route('gente.colaboradores.documentos.destroy', [
                'colaborador' => $colaborador,
                'documento' => $documento->id,
            ]))
            ->assertRedirect();

        $this->assertSoftDeleted('colaborador_documentos', ['id' => $documento->id]);
        Storage::disk('private')->assertExists($path);
    }

    public function test_colaborador_profile_photo_is_stored_on_the_private_disk(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100215',
            'nombres' => 'Foto',
            'apellidos' => 'Privada',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)->post(route('gente.colaboradores.foto.update', $colaborador), [
            'imagen' => UploadedFile::fake()->image('perfil.jpg')->size(15 * 1024),
        ])->assertRedirect();

        $colaborador->refresh();
        $this->assertNotNull($colaborador->imagen);
        Storage::disk('private')->assertExists($colaborador->imagen);
        Storage::disk('public')->assertMissing($colaborador->imagen);

        $this->actingAs($user)
            ->get(route('gente.colaboradores.foto', $colaborador))
            ->assertOk();
    }

    public function test_profile_photo_over_15_mb_is_rejected_with_an_explanation(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $colaborador = Colaborador::create([
            'cedula' => '900100218',
            'nombres' => 'Foto',
            'apellidos' => 'Grande',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->actingAs($user)->post(route('gente.colaboradores.foto.update', $colaborador), [
            'imagen' => UploadedFile::fake()->image('perfil-grande.jpg')->size(16 * 1024),
        ])->assertSessionHasErrors([
            'imagen' => 'La fotografía no puede superar los 15 MB.',
        ]);

        $this->assertNull($colaborador->fresh()->imagen);
    }

    public function test_colaborador_can_download_only_its_own_private_photo(): void
    {
        Storage::fake('private');
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Colaborador');
        $propio = Colaborador::create([
            'cedula' => '900100216',
            'nombres' => 'Propio',
            'apellidos' => 'Foto',
            'user_id' => $user->id,
            'imagen' => 'colaboradores/propio.jpg',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $ajeno = Colaborador::create([
            'cedula' => '900100217',
            'nombres' => 'Ajeno',
            'apellidos' => 'Foto',
            'imagen' => 'colaboradores/ajeno.jpg',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        Storage::disk('private')->put($propio->imagen, 'foto propia');
        Storage::disk('private')->put($ajeno->imagen, 'foto ajena');

        $this->actingAs($user)
            ->get(route('portal.mi-plan-padrinos.foto', $propio))
            ->assertOk();

        $this->actingAs($user)
            ->get(route('portal.mi-plan-padrinos.foto', $ajeno))
            ->assertForbidden();
    }

    public function test_eliminar_documento_deja_el_registro_en_recuperacion(): void
    {
        Storage::fake('private');
        $user = $this->genteUser();
        $path = 'colaboradores/documentos/cedula.pdf';
        Storage::disk('private')->put($path, 'contenido');
        $colaborador = Colaborador::create([
            'cedula' => '900100214',
            'nombres' => 'Archivo',
            'apellidos' => 'Cedula',
            'is_active' => true,
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);
        $documento = $colaborador->documentos()->create([
            'campo' => 'documento_cedula',
            'path' => $path,
            'nombre_original' => 'cedula.pdf',
            'fecha_documento' => now()->toDateString(),
        ]);

        // El wizard muestra el documento desde colaborador_documentos.
        $this->actingAs($user)
            ->get(route('gente.colaboradores.edit', $colaborador))
            ->assertInertia(fn ($page) => $page
                ->where(
                    'colaborador.documento_cedula.0.deleteUrl',
                    route('gente.colaboradores.documentos.destroy', [
                        'colaborador' => $colaborador,
                        'documento' => $documento->id,
                    ]),
                ));

        // Eliminar hace soft-delete del registro; el archivo se conserva.
        $this->actingAs($user)
            ->delete(route('gente.colaboradores.documentos.destroy', [
                'colaborador' => $colaborador,
                'documento' => $documento->id,
            ]))
            ->assertRedirect();

        $this->assertSoftDeleted($documento);
        Storage::disk('private')->assertExists($path);
    }
}
