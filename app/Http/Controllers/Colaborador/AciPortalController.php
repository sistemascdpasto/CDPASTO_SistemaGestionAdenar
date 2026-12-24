<?php

namespace App\Http\Controllers\Colaborador;

use App\Http\Controllers\Controller;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AciPortalController extends Controller
{
    public function index(Request $request): Response
    {
        $colaborador = $this->colaboradorDeOFallar($request);
        $nombres = trim($colaborador->nombres);
        $apellidos = trim($colaborador->apellidos);
        $variantesNombre = collect([
            "{$nombres} {$apellidos}",
            "{$apellidos} {$nombres}",
            "{$apellidos}, {$nombres}",
        ])
            ->map(fn (string $nombre) => mb_strtolower(trim($nombre), 'UTF-8'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $reportados = Aci::query()
            ->where(function ($query) use ($colaborador): void {
                $query->where('colaborador_id', $colaborador->id);

                if ($colaborador->codigo_qr_skap) {
                    $query->orWhere('qr_reportante', $colaborador->codigo_qr_skap);
                }
            })
            ->latest('fecha_incidente')
            ->latest('id')
            ->paginate(15, [
                'id',
                'folio',
                'fecha_incidente',
                'hora_incidente',
                'ubicacion',
                'area',
                'subarea',
                'zona',
                'subzona',
                'clasificacion',
                'tipo_riesgo',
                'descripcion_ubicacion',
            ], 'reportados_page')
            ->withQueryString()
            ->through(fn (Aci $aci) => [
                'id' => $aci->id,
                'folio' => $aci->folio,
                'fecha_incidente' => $aci->fecha_incidente?->format('Y-m-d'),
                'hora_incidente' => $aci->hora_incidente,
                'ubicacion' => $aci->ubicacion,
                'area' => $aci->area,
                'subarea' => $aci->subarea,
                'zona' => $aci->zona,
                'subzona' => $aci->subzona,
                'clasificacion' => $aci->clasificacion,
                'tipo_riesgo' => $aci->tipo_riesgo,
                'descripcion_ubicacion' => $aci->descripcion_ubicacion,
            ]);

        $involucrados = Aci::query()
            ->when(
                $variantesNombre !== [],
                function ($query) use ($variantesNombre, $colaborador): void {
                    $query->where(function ($query) use ($variantesNombre): void {
                        foreach ($variantesNombre as $nombre) {
                            $query->orWhereRaw('LOWER(TRIM(persona_cometio)) = ?', [$nombre]);
                        }
                    });
                    $query->where(function ($query) use ($colaborador): void {
                        $query->whereNull('colaborador_id')
                            ->orWhere('colaborador_id', '!=', $colaborador->id);

                        if ($colaborador->codigo_qr_skap) {
                            $query->where(function ($query) use ($colaborador): void {
                                $query->whereNull('qr_reportante')
                                    ->orWhere('qr_reportante', '!=', $colaborador->codigo_qr_skap);
                            });
                        }
                    });
                },
                fn ($query) => $query->whereRaw('1 = 0'),
            )
            ->latest('fecha_incidente')
            ->latest('id')
            ->paginate(15, [
                'id',
                'folio',
                'fecha_incidente',
                'hora_incidente',
                'reporte_de',
                'descripcion',
                'posible_solucion',
                'descripcion_ubicacion',
                'descripcion_tipo_riesgo',
            ], 'involucrados_page')
            ->withQueryString()
            ->through(fn (Aci $aci) => [
                'id' => $aci->id,
                'folio' => $aci->folio,
                'fecha_incidente' => $aci->fecha_incidente?->format('Y-m-d'),
                'hora_incidente' => $aci->hora_incidente,
                'reporte_de' => $aci->reporte_de,
                'descripcion' => $aci->descripcion,
                'posible_solucion' => $aci->posible_solucion,
                'descripcion_ubicacion' => $aci->descripcion_ubicacion,
                'descripcion_tipo_riesgo' => $aci->descripcion_tipo_riesgo,
            ]);

        return Inertia::render('colaborador/mis-acis/index', [
            'reportados' => $reportados,
            'involucrados' => $involucrados,
        ]);
    }

    private function colaboradorDeOFallar(Request $request): Colaborador
    {
        return $request->user()->colaborador ?? abort(
            403,
            'Tu cuenta todavía no está vinculada a un registro de colaborador. Contacta a un administrador.'
        );
    }
}
