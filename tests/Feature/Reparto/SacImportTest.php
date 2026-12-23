<?php

namespace Tests\Feature\Reparto;

use App\Models\Seguridad\Colaborador;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SacImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Reparto', 'web');
    }

    public function test_importa_sac_con_periodo_de_modulacion_y_sin_vincular_responsable_a_colaborador(): void
    {
        $colaborador = Colaborador::create([
            'cedula' => '51000001',
            'nombres' => 'Juan',
            'apellidos' => 'Responsable',
            'cargo' => 'Conductor',
            'area' => 'Operativa',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $user = User::factory()->create();
        $user->assignRole('Reparto');
        $modulacion = Modulacion::create([
            'fecha' => '2026-11-18',
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC510',
            'doc_tras' => 'OTM-510',
            'tripulacion' => [[
                'colaborador_id' => $colaborador->id,
                'cedula' => $colaborador->cedula,
                'nombres' => $colaborador->nombre_completo,
            ]],
        ]);

        $archivo = UploadedFile::fake()->createWithContent(
            'sac.csv',
            "AÑO,MES,NUMERO DE CASO ESTANDAR,FECHA,RESPONSABLE,DOCUMENTO DE TRANSPORTE,CUMPLIMIENTO CIERRE\n"
                . "2025,Octubre,CASO-510,2026-11-18,Juan Responsable,OTM-510,NO CUMPLE\n"
        );

        $this->actingAs($user)
            ->post(route('reparto.sac.importar'), [
                'archivo' => $archivo,
                'mes' => '11',
                'anio' => '2026',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('sac', [
            'numero_caso_estandar' => 'CASO-510',
            'mes' => '11',
            'anio' => '2026',
            'documento_transporte' => 'OTM-510',
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
        ]);

        $this->assertFalse(Schema::hasColumn('sac', 'colaborador_id'));
        $this->assertDatabaseHas('colaboradores', [
            'id' => $colaborador->id,
            'cedula' => '51000001',
        ]);
    }

    public function test_migrations_add_and_backfill_modulation_references_for_legacy_sac_rows(): void
    {
        $modulacion = Modulacion::create([
            'fecha' => '2026-11-18',
            'centro' => 'UC',
        ]);
        $item = ModulacionItem::create([
            'modulacion_id' => $modulacion->id,
            'placa' => 'UC510',
            'doc_tras' => 'OTM-510',
        ]);

        Schema::table('sac', function (Blueprint $table): void {
            $table->dropIndex('sac_modulacion_id_documento_transporte_index');
            $table->dropConstrainedForeignId('modulacion_item_id');
            $table->dropConstrainedForeignId('modulacion_id');
        });

        DB::table('sac')->insert([
            'documento_transporte' => 'OTM 510',
            'cumplimiento_cierre' => 'NO CUMPLE',
            'mes' => '11',
            'anio' => '2026',
        ]);

        $schemaMigration = require database_path(
            'migrations/2026_12_23_091639_add_modulation_references_to_sac_table.php'
        );
        $schemaMigration->up();

        $backfillMigration = require database_path(
            'migrations/2026_12_23_091641_backfill_modulation_references_on_sac_table.php'
        );
        $backfillMigration->up();

        $this->assertDatabaseHas('sac', [
            'documento_transporte' => 'OTM 510',
            'modulacion_id' => $modulacion->id,
            'modulacion_item_id' => $item->id,
        ]);
    }
}
