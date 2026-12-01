<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\Cargo;
use App\Models\Gente\ColaboradorCalificacion;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\CorreccionMarcacion;
use App\Models\Gente\DpoAcademy;
use App\Models\Gente\OpcionCatalogo;
use App\Models\GeovictoriaAsistencia;
use App\Models\Reparto\CompensacionVariable;
use App\Models\Reparto\CompensacionVariableDiaria;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\ModulacionNovedad;
use App\Models\Seguridad\CargoExamen;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use App\Models\Seguridad\EncuestaMorbilidad;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CargoController extends Controller
{
    private const REFERENCIAS_CARGO = [
        [Colaborador::class, null],
        [ColaboradorCargo::class, ''],
        [ColaboradorContrato::class, null],
        [GeovictoriaAsistencia::class, null],
        [ColaboradorCalificacion::class, null],
        [CorreccionMarcacion::class, null],
        [DpoAcademy::class, null],
        [CompensacionVariable::class, null],
        [CompensacionVariableDiaria::class, null],
        [EventosTripulacion::class, null],
        [ModulacionItem::class, null],
        [ModulacionNovedad::class, null],
    ];

    public function update(Request $request, Cargo $cargo): RedirectResponse
    {
        if (is_string($request->input('nombre'))) {
            $request->merge(['nombre' => mb_strtoupper(trim($request->input('nombre')), 'UTF-8')]);
        }

        if (is_string($request->input('area'))) {
            $request->merge(['area' => OpcionCatalogo::normalizarArea($request->input('area'))]);
        }

        $request->validate([
            'nombre'    => ['required', 'string', 'max:100', Rule::unique('cargos', 'nombre')->ignore($cargo->id)],
            'area'      => ['required', Rule::in(OpcionCatalogo::opcionesDe('area'))],
            'valor_cvd' => ['nullable', 'integer', 'min:0'],
        ]);

        $anterior = $cargo->nombre;

        if ($anterior !== $request->nombre && CargoExamen::whereRaw(
            "UPPER(TRIM(COALESCE(cargo, ''))) = ?",
            [mb_strtoupper(trim($request->nombre), 'UTF-8')],
        )->exists()) {
            return back()->withErrors([
                'nombre' => 'Ya existe una matriz de exámenes para ese nombre de cargo. Actualícela antes de renombrar.',
            ])->withInput();
        }

        DB::transaction(function () use ($cargo, $request, $anterior): void {
            $cargo->update([
                'nombre'    => trim($request->nombre),
                'area'      => $request->area,
                'valor_cvd' => $request->valor_cvd,
            ]);

            if ($anterior !== $cargo->nombre) {
                $this->actualizarReferenciasCargo($anterior, $cargo->nombre);
                Cargo::create([
                    'nombre' => $anterior,
                    'nombre_sustituto' => $cargo->nombre,
                ])->delete();
            }

            Colaborador::where('cargo', $cargo->nombre)
                ->where('is_active', true)
                ->update(['area' => $request->area]);

            ColaboradorCargo::where('cargo', $cargo->nombre)
                ->where('estado', 'ACTIVO')
                ->update(['area' => $request->area]);

            ColaboradorContrato::where('cargo', $cargo->nombre)
                ->where('estado', 'activo')
                ->update(['area' => $request->area]);
        });

        return back()->with('status', 'Cargo actualizado correctamente.');
    }

    public function destroy(Cargo $cargo): RedirectResponse
    {
        DB::transaction(function () use ($cargo): void {
            $this->actualizarReferenciasCargo($cargo->nombre, null);
            $cargo->delete();
        });

        return back()->with('status', 'Cargo eliminado. Los registros asociados quedaron sin ese cargo.');
    }

    private function actualizarReferenciasCargo(string $anterior, ?string $nuevo): void
    {
        $nombreAnterior = mb_strtoupper(trim($anterior), 'UTF-8');

        foreach (self::REFERENCIAS_CARGO as [$modelo, $valorVacio]) {
            $modelo::query()
                ->whereRaw("UPPER(TRIM(COALESCE(cargo, ''))) = ?", [$nombreAnterior])
                ->update(['cargo' => $nuevo ?? $valorVacio]);
        }

        EncuestaMorbilidad::query()
            ->whereRaw("UPPER(TRIM(COALESCE(cargo_paso1, ''))) = ?", [$nombreAnterior])
            ->update(['cargo_paso1' => $nuevo]);

        $matriz = CargoExamen::query()
            ->whereRaw("UPPER(TRIM(COALESCE(cargo, ''))) = ?", [$nombreAnterior]);

        if ($nuevo === null) {
            $matriz->delete();
        } else {
            $matriz->update(['cargo' => $nuevo]);
        }

        ModulacionItem::query()
            ->whereNotNull('tripulacion')
            ->chunkById(200, function ($items) use ($nombreAnterior, $nuevo): void {
                foreach ($items as $item) {
                    $tripulacion = $item->tripulacion;
                    $cambio = false;

                    foreach ($tripulacion ?? [] as $indice => $miembro) {
                        if (! is_array($miembro) || ! isset($miembro['cargo'])) {
                            continue;
                        }

                        if (mb_strtoupper(trim((string) $miembro['cargo']), 'UTF-8') === $nombreAnterior) {
                            $tripulacion[$indice]['cargo'] = $nuevo;
                            $cambio = true;
                        }
                    }

                    if ($cambio) {
                        $item->update(['tripulacion' => $tripulacion]);
                    }
                }
            });
    }
}
