<?php

namespace App\Http\Controllers\Seguridad;

use App\Http\Controllers\Controller;
use App\Http\Requests\Seguridad\ConsultarHistorialAciRequest;
use App\Models\Seguridad\Aci;
use App\Models\Seguridad\Colaborador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AciController extends Controller
{
    public function index(Request $request): Response
    {
        $filtros = $request->only(['folio', 'fecha_desde', 'fecha_hasta', 'colaborador', 'tipo_riesgo', 'mes', 'anio', 'area', 'centro']);
        if (
            blank($filtros['fecha_desde'] ?? null)
            && blank($filtros['fecha_hasta'] ?? null)
            && blank($filtros['mes'] ?? null)
            && blank($filtros['anio'] ?? null)
        ) {
            $mesActual = now();
            $filtros['fecha_desde'] = $mesActual->copy()->startOfMonth()->toDateString();
            $filtros['fecha_hasta'] = $mesActual->copy()->endOfMonth()->toDateString();
        }

        $acisQuery = Aci::query()
            ->when($filtros['folio'] ?? null, fn ($query, $folio) => $query->where('folio', 'like', "%{$folio}%"))
            ->when($filtros['fecha_desde'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '>=', $fecha))
            ->when($filtros['fecha_hasta'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '<=', $fecha))
            ->when($filtros['mes'] ?? null, fn ($query, $mes) => $query->whereMonth('fecha_incidente', $mes))
            ->when($filtros['anio'] ?? null, fn ($query, $anio) => $query->whereYear('fecha_incidente', $anio))
            ->when($filtros['area'] ?? null, fn ($query, $area) => $query->where('area', 'like', "%{$area}%"))
            ->when($filtros['centro'] ?? null, fn ($query, $centro) => $query->whereHas('colaborador', fn ($q) => $q->where('centro', $centro)))
            ->when($filtros['tipo_riesgo'] ?? null, fn ($query, $tipo) => $query->where('tipo_riesgo', 'like', "%{$tipo}%"))
            ->when(
                $filtros['colaborador'] ?? null,
                fn ($query, $texto) => $query->whereHas('colaborador', function ($q) use ($texto) {
                    $q->where('nombres', 'like', "%{$texto}%")
                        ->orWhere('apellidos', 'like', "%{$texto}%")
                        ->orWhere('cedula', 'like', "%{$texto}%")
                        ->orWhere('codigo_qr_skap', 'like', "%{$texto}%");
                }),
            );

        $acis = (clone $acisQuery)
            ->with('colaborador:id,nombres,apellidos,cedula,centro')
            ->latest('fecha_incidente')
            ->paginate(15)
            ->withQueryString();

        $colaboradores = (clone $acisQuery)
            ->whereNotNull('colaborador_id')
            ->select('colaborador_id')
            ->selectRaw('COUNT(*) as cantidad, MAX(fecha_incidente) as ultima_fecha')
            ->with('colaborador:id,nombres,apellidos,cedula')
            ->groupBy('colaborador_id')
            ->orderByDesc('ultima_fecha')
            ->orderBy('colaborador_id')
            ->paginate(15, ['*'], 'colaboradores_page')
            ->withQueryString()
            ->through(fn (Aci $fila) => [
                'id' => $fila->colaborador_id,
                'colaborador_id' => $fila->colaborador_id,
                'colaborador' => trim("{$fila->colaborador?->apellidos} {$fila->colaborador?->nombres}"),
                'cedula' => $fila->colaborador?->cedula,
                'cantidad' => (int) $fila->cantidad,
                'ultima_fecha' => $fila->ultima_fecha,
            ]);

        $aciPorArea = $this->aciPorArea($filtros);
        $cumplimiento = $this->cumplimientoPorColaborador($request, $filtros);

        return Inertia::render('seguridad/acis/index', [
            'acis' => $acis,
            'colaboradores' => $colaboradores,
            'filters' => $filtros,
            'aciPorArea' => $aciPorArea,
            'cumplimiento' => $cumplimiento,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return array<int, array{area: string, cantidad: int}>
     */
    private function aciPorArea(array $filtros): array
    {
        return Aci::query()
            ->whereNotNull('area')
            ->where('area', '!=', '')
            ->when($filtros['fecha_desde'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '>=', $fecha))
            ->when($filtros['fecha_hasta'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '<=', $fecha))
            ->select('area', DB::raw('COUNT(*) as total'))
            ->groupBy('area')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($fila) => ['area' => $fila->area, 'cantidad' => (int) $fila->total])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filtros
     */
    private function cumplimientoPorColaborador(Request $request, array $filtros): LengthAwarePaginator
    {
        $fechaDesde = trim((string) ($filtros['fecha_desde'] ?? ''));
        $fechaHasta = trim((string) ($filtros['fecha_hasta'] ?? ''));

        if ($fechaDesde === '' && $fechaHasta === '') {
            $inicio = now()->startOfMonth();
            $fin = now()->startOfMonth();
        } else {
            $fechaBase = $fechaDesde !== '' ? $fechaDesde : $fechaHasta;
            $inicio = Carbon::parse($fechaBase)->startOfMonth();
            $fin = Carbon::parse($fechaHasta !== '' ? $fechaHasta : $fechaBase)->startOfMonth();
        }

        $periodos = [];
        if ($inicio->lte($fin)) {
            $cursor = $inicio->copy();
            while ($cursor->lte($fin)) {
                $periodos[] = $cursor->format('Y-m');
                $cursor->addMonth();
            }
        }

        $colaboradores = Colaborador::query()
            ->whereNotNull('codigo_qr_skap')
            ->where('is_active', true)
            ->when(trim((string) ($filtros['colaborador'] ?? '')) !== '', function ($query) use ($filtros) {
                $texto = trim((string) $filtros['colaborador']);
                $query->where(function ($query) use ($texto) {
                    $query->where('nombres', 'like', "%{$texto}%")
                        ->orWhere('apellidos', 'like', "%{$texto}%")
                        ->orWhere('cedula', 'like', "%{$texto}%")
                        ->orWhere('codigo_qr_skap', 'like', "%{$texto}%");
                });
            })
            ->orderBy('apellidos')
            ->orderBy('nombres')
            ->get(['id', 'nombres', 'apellidos', 'cedula']);

        $conteos = collect();
        if ($periodos !== []) {
            $fechaInicio = Carbon::createFromFormat('Y-m', $periodos[0])->startOfMonth();
            $fechaFin = Carbon::createFromFormat('Y-m', $periodos[array_key_last($periodos)])->endOfMonth();
            $conteos = Aci::query()
                ->whereBetween('fecha_incidente', [$fechaInicio->toDateString(), $fechaFin->toDateString()])
                ->whereNotNull('colaborador_id')
                ->selectRaw('SUBSTR(fecha_incidente, 1, 7) as periodo, colaborador_id, COUNT(*) as cantidad')
                ->groupByRaw('SUBSTR(fecha_incidente, 1, 7), colaborador_id')
                ->get()
                ->mapWithKeys(fn ($fila) => ["{$fila->periodo}:{$fila->colaborador_id}" => (int) $fila->cantidad]);
        }

        $filas = collect($periodos)->flatMap(fn ($periodo) => $colaboradores->map(function ($colaborador) use ($periodo, $conteos) {
            $cantidad = (int) ($conteos["{$periodo}:{$colaborador->id}"] ?? 0);

            return [
                'id' => "{$periodo}:{$colaborador->id}",
                'periodo' => $periodo,
                'colaborador_id' => $colaborador->id,
                'colaborador' => trim("{$colaborador->apellidos} {$colaborador->nombres}"),
                'cedula' => $colaborador->cedula,
                'cantidad' => $cantidad,
                'faltantes' => max(0, 4 - $cantidad),
                'cumple' => $cantidad >= 4,
            ];
        }))->values();

        $porPagina = 15;
        $pagina = max(1, $request->integer('cumplimiento_page', 1));

        return new LengthAwarePaginator(
            $filas->forPage($pagina, $porPagina)->values(),
            $filas->count(),
            $porPagina,
            $pagina,
            [
                'path' => $request->url(),
                'query' => $request->query(),
                'pageName' => 'cumplimiento_page',
            ],
        );
    }

    public function show(Aci $aci): Response
    {
        $aci->load(['colaborador', 'asignador', 'asignado']);

        return Inertia::render('seguridad/acis/show', [
            'aci' => $aci,
        ]);
    }

    public function historialColaborador(ConsultarHistorialAciRequest $request, Colaborador $colaborador): JsonResponse
    {
        $filtros = $request->validated();

        $historial = Aci::query()
            ->where('colaborador_id', $colaborador->id)
            ->when($filtros['periodo'] ?? null, function ($query, string $periodo): void {
                $fechaInicio = Carbon::parse("{$periodo}-01")->startOfMonth();
                $query->whereBetween('fecha_incidente', [$fechaInicio->toDateString(), $fechaInicio->copy()->endOfMonth()->toDateString()]);
            })
            ->when($filtros['fecha_desde'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '>=', $fecha))
            ->when($filtros['fecha_hasta'] ?? null, fn ($query, $fecha) => $query->whereDate('fecha_incidente', '<=', $fecha))
            ->when($filtros['folio'] ?? null, fn ($query, $folio) => $query->where('folio', 'like', "%{$folio}%"))
            ->when($filtros['area'] ?? null, fn ($query, $area) => $query->where('area', 'like', "%{$area}%"))
            ->when($filtros['tipo_riesgo'] ?? null, fn ($query, $tipo) => $query->where('tipo_riesgo', 'like', "%{$tipo}%"))
            ->when($filtros['centro'] ?? null, fn ($query, $centro) => $query->whereHas('colaborador', fn ($query) => $query->where('centro', $centro)))
            ->latest('fecha_incidente')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return response()->json(['historial' => $historial]);
    }
}
