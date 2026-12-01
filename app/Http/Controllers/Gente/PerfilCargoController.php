<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\PerfilCargo;
use App\Models\Seguridad\ColaboradorCargo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PerfilCargoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'nombre'       => ['required', 'string', 'max:150', 'unique:perfiles_cargos,nombre'],
            'observaciones' => ['required', 'string', 'max:5000'],
        ]);

        PerfilCargo::create($request->only('nombre', 'observaciones'));

        return back()->with('status', 'Perfil de cargo agregado correctamente.');
    }

    public function update(Request $request, PerfilCargo $perfilCargo): RedirectResponse
    {
        $request->validate([
            'nombre'       => ['required', 'string', 'max:150', Rule::unique('perfiles_cargos', 'nombre')->ignore($perfilCargo->id)],
            'observaciones' => ['required', 'string', 'max:5000'],
        ]);

        $nombreAnterior = $perfilCargo->nombre;

        DB::transaction(function () use ($perfilCargo, $request, $nombreAnterior): void {
            $perfilCargo->update($request->only('nombre', 'observaciones'));

            ColaboradorCargo::where('perfil_nombre', $nombreAnterior)
                ->update([
                    'perfil_nombre' => $perfilCargo->nombre,
                    'perfil'        => $perfilCargo->observaciones,
                ]);
        });

        return back()->with('status', 'Perfil actualizado correctamente.');
    }

    public function destroy(PerfilCargo $perfilCargo): RedirectResponse
    {
        DB::transaction(function () use ($perfilCargo): void {
            ColaboradorCargo::where('perfil_nombre', $perfilCargo->nombre)
                ->update(['perfil_nombre' => null]);

            $perfilCargo->delete();
        });

        return back()->with('status', 'Perfil eliminado. El texto de funciones se conserva en el historial existente.');
    }
}
