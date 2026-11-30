<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\Cargo;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CargoController extends Controller
{
    public function update(Request $request, Cargo $cargo): RedirectResponse
    {
        $request->validate([
            'nombre'    => ['required', 'string', 'max:100'],
            'area'      => ['required', 'string', 'in:Operativa,Administrativa'],
            'valor_cvd' => ['nullable', 'integer', 'min:0'],
        ]);

        $anterior = $cargo->nombre;
        DB::transaction(function () use ($cargo, $request, $anterior): void {
            $cargo->update([
                'nombre'    => trim($request->nombre),
                'area'      => $request->area,
                'valor_cvd' => $request->valor_cvd,
            ]);

            if ($anterior !== $cargo->nombre) {
                Colaborador::where('cargo', $anterior)->update(['cargo' => $cargo->nombre]);
                ColaboradorCargo::where('cargo', $anterior)->update(['cargo' => $cargo->nombre]);
            }

            Colaborador::where('cargo', $cargo->nombre)
                ->where('is_active', true)
                ->update(['area' => $request->area]);

            ColaboradorCargo::where('cargo', $cargo->nombre)
                ->where('estado', 'ACTIVO')
                ->update(['area' => $request->area]);
        });

        return back()->with('status', 'Cargo actualizado correctamente.');
    }

    public function destroy(Cargo $cargo): RedirectResponse
    {
        // Deja el campo vacío — no rompe FK porque es string libre
        Colaborador::where('cargo', $cargo->nombre)->update(['cargo' => null]);
        ColaboradorCargo::where('cargo', $cargo->nombre)->update(['cargo' => '']);

        $cargo->delete();

        return back()->with('status', 'Cargo eliminado. Los colaboradores que lo usaban quedaron con ese campo vacío.');
    }
}
