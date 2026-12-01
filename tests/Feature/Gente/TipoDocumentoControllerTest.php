<?php

namespace Tests\Feature\Gente;

use App\Models\Gente\TipoDocumento;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TipoDocumentoControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_renaming_and_deleting_a_document_type_updates_collaborators_and_catalog(): void
    {
        Role::create(['name' => 'Gente', 'guard_name' => 'web']);
        Role::create(['name' => 'Colaborador', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Gente');

        $tipo = TipoDocumento::create([
            'nombre' => 'Documento anterior',
            'es_personalizado' => true,
        ]);
        $colaborador = Colaborador::create([
            'cedula' => '900100700',
            'nombres' => 'Documento',
            'apellidos' => 'Catalogo',
            'tipo_documento' => 'Documento anterior',
        ]);

        $this->actingAs($user)
            ->patch(route('gente.tipos-documento.update', $tipo), [
                'nombre' => 'Documento actualizado',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('colaboradores', [
            'id' => $colaborador->id,
            'tipo_documento' => 'Documento actualizado',
        ]);

        $this->actingAs($user)
            ->get(route('gente.configuracion-catalogo.index'))
            ->assertInertia(fn ($page) => $page->where('tiposDocumento', function ($tipos) {
                return collect($tipos)->contains(fn ($tipo) => $tipo['nombre'] === 'Documento actualizado');
            }));

        $this->actingAs($user)
            ->delete(route('gente.tipos-documento.destroy', $tipo))
            ->assertRedirect();

        $this->assertDatabaseHas('colaboradores', [
            'id' => $colaborador->id,
            'tipo_documento' => null,
        ]);

        $this->actingAs($user)
            ->get(route('gente.configuracion-catalogo.index'))
            ->assertInertia(fn ($page) => $page->where('tiposDocumento', function ($tipos) {
                return ! collect($tipos)->contains(fn ($tipo) => $tipo['nombre'] === 'Documento actualizado');
            }));
    }
}
