<?php

namespace Tests\Feature\Colaborador;

use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use App\Models\UserSubmoduleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AciPortalTest extends TestCase
{
    use RefreshDatabase;

    private function colaboradorUser(): array
    {
        Role::findOrCreate('Colaborador', 'web');
        $user = User::factory()->create();
        $user->assignRole('Colaborador');
        $colaborador = Colaborador::create([
            'user_id' => $user->id,
            'cedula' => '1002003004',
            'nombres' => 'Laura',
            'apellidos' => 'Portal',
            'codigo_qr_skap' => 'QR-LAURA',
            'estado_registro' => 'completo',
            'is_active' => true,
        ]);

        return [$user, $colaborador];
    }

    public function test_mis_acis_separa_reportes_y_involucramiento_y_limita_los_campos_visibles(): void
    {
        [$user, $colaborador] = $this->colaboradorUser();
        $otroColaborador = Colaborador::create([
            'cedula' => '2003004005',
            'nombres' => 'Mario',
            'apellidos' => 'Ejemplo',
            'codigo_qr_skap' => 'QR-MARIO',
            'estado_registro' => 'completo',
            'is_active' => true,
        ]);

        Aci::create([
            'folio' => 'REPORTADO-1',
            'colaborador_id' => $colaborador->id,
            'qr_reportante' => 'QR-LAURA',
            'fecha_incidente' => '2026-12-10',
            'hora_incidente' => '10:30',
            'ubicacion' => 'Bodega',
            'area' => 'Operaciones',
            'clasificacion' => 'Condición insegura',
            'tipo_riesgo' => 'Locativo',
        ]);
        Aci::create([
            'folio' => 'REPORTADO-POR-QR',
            'qr_reportante' => 'QR-LAURA',
            'fecha_incidente' => '2026-11-10',
            'ubicacion' => 'Patio',
            'clasificacion' => 'Acto inseguro',
        ]);
        Aci::create([
            'folio' => 'INVOLUCRADO-1',
            'colaborador_id' => $otroColaborador->id,
            'qr_reportante' => 'QR-MARIO',
            'fecha_incidente' => '2026-12-09',
            'hora_incidente' => '08:15',
            'reporte_de' => 'Acto inseguro',
            'persona_cometio' => 'Laura Portal',
            'persona_cometio_pin' => 'PIN-PRIVADO',
            'ubicacion' => 'Ubicación no autorizada',
            'clasificacion' => 'Clasificación no autorizada',
            'descripcion' => 'Descripción visible',
            'posible_solucion' => 'Solución visible',
            'descripcion_ubicacion' => 'Descripción de ubicación visible',
            'descripcion_tipo_riesgo' => 'Descripción de riesgo visible',
            'estatus_asignacion' => 'Estatus no autorizado',
        ]);
        Aci::create([
            'folio' => 'INVOLUCRADO-2',
            'colaborador_id' => $otroColaborador->id,
            'qr_reportante' => 'QR-MARIO',
            'fecha_incidente' => '2026-12-08',
            'persona_cometio' => 'laura portal',
            'descripcion' => 'Segundo ACI involucrado',
        ]);
        Aci::create([
            'folio' => 'OTRA-PERSONA',
            'colaborador_id' => $otroColaborador->id,
            'persona_cometio' => 'Otra Persona',
        ]);
        Aci::create([
            'folio' => 'REPORTADO-Y-INVOLUCRADO',
            'colaborador_id' => $colaborador->id,
            'qr_reportante' => 'QR-LAURA',
            'persona_cometio' => 'Laura Portal',
            'fecha_incidente' => '2026-12-07',
        ]);

        $this->actingAs($user)
            ->get(route('portal.mis-acis', ['colaborador_id' => $otroColaborador->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('colaborador/mis-acis/index')
                ->where('reportados.total', 3)
                ->where('reportados.data', function ($rows) {
                    $folios = collect($rows)->pluck('folio')->all();

                    return in_array('REPORTADO-1', $folios, true)
                        && in_array('REPORTADO-POR-QR', $folios, true)
                        && in_array('REPORTADO-Y-INVOLUCRADO', $folios, true);
                })
                ->where('reportados.data.0.ubicacion', 'Bodega')
                ->where('reportados.data.0.clasificacion', 'Condición insegura')
                ->where('involucrados.total', 2)
                ->where('involucrados.data', function ($rows) {
                    $filas = collect($rows)->keyBy('folio');
                    $esperados = [
                        'id',
                        'folio',
                        'fecha_incidente',
                        'hora_incidente',
                        'reporte_de',
                        'descripcion',
                        'posible_solucion',
                        'descripcion_ubicacion',
                        'descripcion_tipo_riesgo',
                    ];

                    return isset($filas['INVOLUCRADO-1'])
                        && isset($filas['INVOLUCRADO-2'])
                        && array_keys($filas['INVOLUCRADO-1']) === $esperados
                        && $filas['INVOLUCRADO-1']['descripcion'] === 'Descripción visible';
                })
            );
    }

    public function test_cuenta_sin_colaborador_vinculado_no_puede_ver_mis_acis(): void
    {
        Role::findOrCreate('Colaborador', 'web');
        $user = User::factory()->create();
        $user->assignRole('Colaborador');

        $this->actingAs($user)
            ->get(route('portal.mis-acis'))
            ->assertForbidden();
    }

    public function test_personalizacion_de_usuario_controla_el_acceso_a_mis_acis(): void
    {
        [$user] = $this->colaboradorUser();
        $user->update(['modulos_personalizados' => true]);

        $this->actingAs($user)
            ->get(route('portal.mis-acis'))
            ->assertForbidden();

        UserSubmoduleAccess::create([
            'user_id' => $user->id,
            'module_slug' => 'seguridad',
            'submodule_key' => 'mis-acis',
        ]);

        $this->actingAs($user)
            ->get(route('portal.mis-acis'))
            ->assertOk();
    }
}
