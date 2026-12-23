<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\OpcionCatalogo;
use App\Models\Gente\Cargo;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OpcionCatalogoControllerTest extends TestCase
{
    use RefreshDatabase;

    private function genteUser(): User
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $user->assignRole('Gente');

        return $user;
    }

    private function crearReferenciasCentro(string $centro): void
    {
        DB::table('dpo_academy')->insert(['nombre' => 'Registro DPO', 'centro' => $centro]);
        DB::table('checklist_vehiculos')->insert(['id_form' => 'FORM-'.$centro, 'centro' => $centro]);
        DB::table('medicion_tiempos_inventario')->insert([
            'fecha_medicion' => '2026-01-01',
            'placa_vehiculo' => 'AAA111',
            'centro' => $centro,
        ]);
        DB::table('vehiculos')->insert(['placa' => 'AAA111', 'centro' => $centro]);
        DB::table('modulaciones')->insert(['fecha' => '2026-01-01', 'centro' => $centro]);
        DB::table('eventos_tripulacion')->insert([
            'fecha' => '2026-01-01',
            'placa' => 'AAA111',
            'nombre' => 'Registro de evento',
            'centro' => $centro,
        ]);
        DB::table('compensaciones_variables_diarias')->insert([
            'fecha' => '2026-01-01',
            'centro' => $centro,
            'valor_var' => 125000,
        ]);
    }

    public function test_arl_in_use_cannot_be_deleted_or_cleared_on_colaboradores(): void
    {
        $user = $this->genteUser();
        $arl = OpcionCatalogo::create([
            'categoria' => 'arl',
            'nombre' => 'YYY',
            'es_personalizado' => true,
        ]);
        Colaborador::create([
            'cedula' => '900100400',
            'nombres' => 'Colaborador',
            'apellidos' => 'Con ARL',
            'arl' => 'YYY',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $arl))
            ->assertSessionHasErrors('opcionCatalogo');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $arl->id]);
        $this->assertDatabaseHas('colaboradores', ['cedula' => '900100400', 'arl' => 'YYY']);
    }

    public function test_unused_arl_can_be_deleted(): void
    {
        $user = $this->genteUser();
        $arl = OpcionCatalogo::create([
            'categoria' => 'arl',
            'nombre' => 'YYY',
            'es_personalizado' => true,
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $arl))
            ->assertRedirect();

        $this->assertDatabaseMissing('opciones_catalogo', ['id' => $arl->id]);
    }

    public function test_renaming_and_deleting_generic_options_updates_each_colaborador_field(): void
    {
        $user = $this->genteUser();
        $valores = [
            'eps' => 'EPS ANTERIOR',
            'afp' => 'AFP ANTERIOR',
            'arl' => 'ARL ANTERIOR',
            'estado_civil' => 'ESTADO ANTERIOR',
            'centro' => 'CENTRO ANTERIOR',
            'centro_trabajo' => 'CENTRO TRABAJO ANTERIOR',
        ];
        $opciones = collect($valores)->map(fn (string $nombre, string $categoria) => OpcionCatalogo::create([
            'categoria' => $categoria,
            'nombre' => $nombre,
            'es_personalizado' => true,
        ]));
        $colaborador = Colaborador::create([
            'cedula' => '900100405',
            'nombres' => 'Catalogo',
            'apellidos' => 'General',
            ...$valores,
        ]);

        foreach ($opciones as $opcion) {
            $nuevoNombre = $opcion->nombre.' ACTUALIZADO';

            $this->actingAs($user)
                ->patch(route('gente.opciones-catalogo.update', $opcion), ['nombre' => $nuevoNombre])
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('colaboradores', [
                'id' => $colaborador->id,
                $opcion->categoria => $nuevoNombre,
            ]);
        }

        foreach ($opciones->except($opciones->search(fn ($opcion) => $opcion->categoria === 'arl')) as $opcion) {
            $this->actingAs($user)
                ->delete(route('gente.opciones-catalogo.destroy', $opcion))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('colaboradores', [
                'id' => $colaborador->id,
                $opcion->categoria => null,
            ]);
        }
    }

    public function test_profile_options_can_be_managed_and_update_colaborador_references(): void
    {
        $user = $this->genteUser();

        $this->actingAs($user)
            ->post(route('gente.opciones-catalogo.store'), [
                'categoria' => 'perfil_colaborador',
                'nombre' => 'PERFIL ANTERIOR',
            ])
            ->assertSessionHasNoErrors();

        $opcion = OpcionCatalogo::query()
            ->where('categoria', 'perfil_colaborador')
            ->where('nombre', 'PERFIL ANTERIOR')
            ->firstOrFail();
        $colaborador = Colaborador::create([
            'cedula' => '900100406',
            'nombres' => 'Perfil',
            'apellidos' => 'Catalogo',
            'perfil_configuracion' => $opcion->nombre,
        ]);

        $this->actingAs($user)
            ->patch(route('gente.opciones-catalogo.update', $opcion), ['nombre' => 'PERFIL ACTUALIZADO'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('colaboradores', [
            'id' => $colaborador->id,
            'perfil_configuracion' => 'PERFIL ACTUALIZADO',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $opcion))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('colaboradores', [
            'id' => $colaborador->id,
            'perfil_configuracion' => null,
        ]);
    }

    public function test_area_update_normalizes_all_existing_assignments_to_uppercase(): void
    {
        $user = $this->genteUser();
        $area = OpcionCatalogo::where('categoria', 'area')->where('nombre', 'OPERATIVA')->firstOrFail();
        $area->update(['nombre' => 'Operativa']);
        $colaborador = Colaborador::create([
            'cedula' => '900100401',
            'nombres' => 'Colaborador',
            'apellidos' => 'Operativo',
            'area' => 'Operativa',
        ]);
        $cargo = Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $cargoHistorial = ColaboradorCargo::create([
            'colaborador_id' => $colaborador->id,
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2026-01-01',
            'estado' => 'ACTIVO',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'FIJO',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.opciones-catalogo.update', $area), ['nombre' => ' operativa '])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $area->id, 'nombre' => 'OPERATIVA']);
        $this->assertDatabaseHas('colaboradores', ['id' => $colaborador->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('cargos', ['id' => $cargo->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('colaborador_cargos', ['id' => $cargoHistorial->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contrato->id, 'area' => 'OPERATIVA']);
    }

    public function test_area_catalog_rejects_values_outside_supported_calculation_areas(): void
    {
        $this->actingAs($this->genteUser())
            ->post(route('gente.opciones-catalogo.store'), [
                'categoria' => 'area',
                'nombre' => 'Operativa nueva',
            ])
            ->assertSessionHasErrors('nombre');

        $this->assertDatabaseMissing('opciones_catalogo', [
            'categoria' => 'area',
            'nombre' => 'OPERATIVA NUEVA',
        ]);
    }

    public function test_used_area_cannot_be_deleted_or_cleared_from_assignments(): void
    {
        $user = $this->genteUser();
        $area = OpcionCatalogo::where('categoria', 'area')->where('nombre', 'ADMINISTRATIVA')->firstOrFail();
        $colaborador = Colaborador::create([
            'cedula' => '900100402',
            'nombres' => 'Colaborador',
            'apellidos' => 'Administrativo',
            'area' => 'Administrativa',
        ]);
        $cargo = Cargo::create(['nombre' => 'AUXILIAR', 'area' => 'Administrativa']);
        $cargoHistorial = ColaboradorCargo::create([
            'colaborador_id' => $colaborador->id,
            'cargo' => 'AUXILIAR',
            'area' => 'Administrativa',
            'fecha_inicio' => '2026-01-01',
            'estado' => 'ACTIVO',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'FIJO',
            'cargo' => 'AUXILIAR',
            'area' => 'Administrativa',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $area))
            ->assertRedirect()
            ->assertSessionHasErrors('opcionCatalogo');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $area->id, 'nombre' => 'ADMINISTRATIVA']);
        $this->assertDatabaseHas('colaboradores', ['id' => $colaborador->id, 'area' => 'ADMINISTRATIVA']);
        $this->assertDatabaseHas('cargos', ['id' => $cargo->id, 'area' => 'ADMINISTRATIVA']);
        $this->assertDatabaseHas('colaborador_cargos', ['id' => $cargoHistorial->id, 'area' => 'ADMINISTRATIVA']);
        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contrato->id, 'area' => 'ADMINISTRATIVA']);
    }

    public function test_used_operational_center_cannot_be_renamed_or_deleted(): void
    {
        $user = $this->genteUser();
        $centro = OpcionCatalogo::firstOrCreate(
            ['categoria' => 'centro', 'nombre' => 'UC'],
            ['es_personalizado' => false],
        );
        Colaborador::create([
            'cedula' => '900100407',
            'nombres' => 'Colaborador',
            'apellidos' => 'Centro operativo',
            'centro' => 'UC',
        ]);
        $this->crearReferenciasCentro('UC');

        $this->actingAs($user)
            ->patch(route('gente.opciones-catalogo.update', $centro), ['nombre' => 'Centro Norte'])
            ->assertSessionHasErrors('nombre');

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $centro))
            ->assertSessionHasErrors('opcionCatalogo');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $centro->id, 'nombre' => 'UC']);
        $this->assertDatabaseHas('colaboradores', ['cedula' => '900100407', 'centro' => 'UC']);
    }

    public function test_renaming_a_center_updates_operational_and_catalog_references(): void
    {
        $user = $this->genteUser();
        $centro = OpcionCatalogo::create([
            'categoria' => 'centro',
            'nombre' => 'AA',
            'es_personalizado' => true,
        ]);
        $this->crearReferenciasCentro('AA');

        $this->actingAs($user)
            ->patch(route('gente.opciones-catalogo.update', $centro), ['nombre' => 'BB'])
            ->assertSessionHas('status');

        $this->assertDatabaseHas('opciones_catalogo', ['id' => $centro->id, 'nombre' => 'BB']);
        $this->assertDatabaseHas('dpo_academy', ['nombre' => 'Registro DPO', 'centro' => 'BB']);
        $this->assertDatabaseHas('checklist_vehiculos', ['id_form' => 'FORM-AA', 'centro' => 'BB']);
        $this->assertDatabaseHas('medicion_tiempos_inventario', ['placa_vehiculo' => 'AAA111', 'centro' => 'BB']);
        $this->assertDatabaseHas('vehiculos', ['placa' => 'AAA111', 'centro' => 'BB']);
        $this->assertDatabaseHas('modulaciones', ['fecha' => '2026-01-01', 'centro' => 'BB']);
        $this->assertDatabaseHas('eventos_tripulacion', ['placa' => 'AAA111', 'centro' => 'BB']);
        $this->assertDatabaseHas('compensaciones_variables_diarias', ['fecha' => '2026-01-01', 'centro' => 'BB']);
    }

    public function test_tipo_contrato_rename_updates_colaboradores_contracts_and_documents(): void
    {
        $user = $this->genteUser();
        $tipo = OpcionCatalogo::create([
            'categoria' => 'tipo_contrato',
            'nombre' => 'FIJO',
            'es_personalizado' => true,
        ]);
        $colaborador = Colaborador::create([
            'cedula' => '900100403',
            'nombres' => 'Colaborador',
            'apellidos' => 'Contrato',
            'tipo_contrato' => 'FIJO',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'FIJO',
        ]);
        $documento = ColaboradorDocumento::create([
            'colaborador_id' => $colaborador->id,
            'campo' => 'documento_contrato',
            'path' => 'contratos/documento.pdf',
            'tipo_contrato' => 'FIJO',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.opciones-catalogo.update', $tipo), ['nombre' => 'Indefinido'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseHas('colaboradores', ['id' => $colaborador->id, 'tipo_contrato' => 'Indefinido']);
        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contrato->id, 'tipo_contrato' => 'Indefinido']);
        $this->assertDatabaseHas('colaborador_documentos', ['id' => $documento->id, 'tipo_contrato' => 'Indefinido']);
    }

    public function test_deleting_tipo_contrato_clears_all_current_contract_references(): void
    {
        $user = $this->genteUser();
        $tipo = OpcionCatalogo::create([
            'categoria' => 'tipo_contrato',
            'nombre' => 'CONTRATO BORRABLE',
            'es_personalizado' => true,
        ]);
        $colaborador = Colaborador::create([
            'cedula' => '900100406',
            'nombres' => 'Contrato',
            'apellidos' => 'Catalogo',
            'tipo_contrato' => 'CONTRATO BORRABLE',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'CONTRATO BORRABLE',
        ]);
        $documento = ColaboradorDocumento::create([
            'colaborador_id' => $colaborador->id,
            'campo' => 'documento_contrato',
            'path' => 'contratos/contrato-borrable.pdf',
            'tipo_contrato' => 'CONTRATO BORRABLE',
        ]);

        $this->actingAs($user)
            ->delete(route('gente.opciones-catalogo.destroy', $tipo))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('colaboradores', ['id' => $colaborador->id, 'tipo_contrato' => null]);
        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contrato->id, 'tipo_contrato' => '']);
        $this->assertDatabaseHas('colaborador_documentos', ['id' => $documento->id, 'tipo_contrato' => null]);
    }

    public function test_area_normalization_migration_updates_existing_records(): void
    {
        $colaborador = Colaborador::create([
            'cedula' => '900100404',
            'nombres' => 'Colaborador',
            'apellidos' => 'Histórico',
            'area' => 'Operativa',
        ]);
        $cargo = Cargo::create(['nombre' => 'CONDUCTOR', 'area' => 'Operativa']);
        $cargoHistorial = ColaboradorCargo::create([
            'colaborador_id' => $colaborador->id,
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
            'fecha_inicio' => '2026-01-01',
            'estado' => 'ACTIVO',
        ]);
        $contrato = ColaboradorContrato::create([
            'colaborador_id' => $colaborador->id,
            'tipo_contrato' => 'FIJO',
            'cargo' => 'CONDUCTOR',
            'area' => 'Operativa',
        ]);

        foreach ([
            ['colaboradores', $colaborador->id],
            ['cargos', $cargo->id],
            ['colaborador_cargos', $cargoHistorial->id],
            ['colaborador_contratos', $contrato->id],
        ] as [$tabla, $id]) {
            DB::table($tabla)->where('id', $id)->update(['area' => 'Operativa']);
        }

        $migration = require database_path('migrations/2026_11_30_145000_normalize_area_catalog_values.php');
        $migration->up();

        $this->assertDatabaseHas('colaboradores', ['id' => $colaborador->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('cargos', ['id' => $cargo->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('colaborador_cargos', ['id' => $cargoHistorial->id, 'area' => 'OPERATIVA']);
        $this->assertDatabaseHas('colaborador_contratos', ['id' => $contrato->id, 'area' => 'OPERATIVA']);
    }
}
