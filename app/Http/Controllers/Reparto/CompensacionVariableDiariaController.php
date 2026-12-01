<?php

namespace App\Http\Controllers\Reparto;

use App\Http\Controllers\Controller;
use App\Models\Reparto\CompensacionVariableDiaria;
use App\Services\Reparto\CompensacionVariableDiariaImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CompensacionVariableDiariaController extends Controller
{
    private function filterMultiSelect($query, string $column, $input, bool $like = false): void
    {
        if (empty($input)) return;
        $values = is_array($input) ? $input : explode(',', (string)$input);
        $values = array_values(array_filter(array_map('trim', $values), fn($v) => $v !== ''));
        if (empty($values)) return;
        if ($like) {
            $query->where(function ($q) use ($column, $values) {
                foreach ($values as $v) $q->orWhere($column, 'like', '%' . $v . '%');
            });
        } else {
            $query->whereIn($column, $values);
        }
    }

    private function applyFilters($query, Request $request): void
    {
        if ($request->filled('fecha_desde')) {
            $query->whereDate('fecha', '>=', $request->input('fecha_desde'));
        }
        if ($request->filled('fecha_hasta')) {
            $query->whereDate('fecha', '<=', $request->input('fecha_hasta'));
        }
        if ($request->filled('anio')) {
            $query->where('anio', (int)$request->input('anio'));
        }
        if ($request->has('mes')) {
            $this->filterMultiSelect($query, 'mes', $request->input('mes'), true);
        }
        if ($request->has('cedula')) {
            $this->filterMultiSelect($query, 'cedula', $request->input('cedula'), true);
        }
        if ($request->has('nombre_completo')) {
            $this->filterMultiSelect($query, 'nombre_completo', $request->input('nombre_completo'), true);
        }
        $busqueda = $request->input('buscar_colaborador');
        if (is_string($busqueda) && trim($busqueda) !== '') {
            $busqueda = trim($busqueda);
            $query->where(function ($sub) use ($busqueda) {
                $sub->where('cedula', 'like', '%' . $busqueda . '%')
                    ->orWhere('nombre_completo', 'like', '%' . $busqueda . '%');
            });
        }
        if ($request->has('cargo')) {
            $this->filterMultiSelect($query, 'cargo', $request->input('cargo'));
        }
        if (is_array($request->input('placa'))) {
            $this->filterMultiSelect($query, 'placa', $request->input('placa'), true);
        } elseif ($request->filled('placa')) {
            $query->where('placa', 'like', '%' . trim((string) $request->input('placa')) . '%');
        }
        if ($request->has('transporte')) {
            $this->filterMultiSelect($query, 'transporte', $request->input('transporte'));
        }
        if ($request->has('rr')) {
            $this->filterMultiSelect($query, 'rr', $request->input('rr'));
        }

        $this->applyCentroPlanFilter($query, $this->centroPlan($request));
        $this->applyAreaOperativaFilter($query);
    }

    private function centroPlan(Request $request): ?string
    {
        $centro = $request->input('centro_plan');
        if (!is_string($centro)) {
            return null;
        }

        $centro = strtoupper(trim($centro));

        return in_array($centro, ['UC', 'UD'], true) ? $centro : null;
    }

    private function applyCentroPlanFilter($query, ?string $centro): void
    {
        if ($centro === null) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->where('compensaciones_variables_diarias.centro', $centro);
    }

    private function applyAreaOperativaFilter($query): void
    {
        $query->whereExists(function ($subquery) {
            $subquery->select(DB::raw(1))
                ->from('colaboradores')
                ->whereColumn('colaboradores.cedula', 'compensaciones_variables_diarias.cedula')
                ->whereNull('colaboradores.deleted_at')
                ->whereRaw("UPPER(TRIM(COALESCE(colaboradores.area, ''))) = ?", ['OPERATIVA']);
        });
    }

    private function calcularTotalesPorDia($query): array
    {
        $records = (clone $query)->whereNotNull('fecha')->get(['fecha', 'rechazos', 'valor_x_dia', 'valor_var', 'valor_perdido']);
        $dias = [];
        $rechazos = [];
        $valorDia = [];
        $valorVar = [];
        $valorPerdido = [];

        $grouped = [];
        foreach ($records as $r) {
            $key = $r->fecha instanceof \DateTimeInterface ? $r->fecha->format('Y-m-d') : (string)$r->fecha;
            if (!isset($grouped[$key])) {
                $grouped[$key] = ['rechazos' => 0, 'valor_x_dia' => 0, 'valor_var' => 0, 'valor_perdido' => 0];
            }
            $grouped[$key]['rechazos'] += (float)($r->rechazos ?? 0);
            $grouped[$key]['valor_x_dia'] += (float)($r->valor_x_dia ?? 0);
            $grouped[$key]['valor_var'] += (float)($r->valor_var ?? 0);
            $grouped[$key]['valor_perdido'] += (float)($r->valor_perdido ?? 0);
        }

        ksort($grouped);
        foreach ($grouped as $fecha => $vals) {
            $dias[] = $fecha;
            $rechazos[] = round($vals['rechazos'], 2);
            $valorDia[] = round($vals['valor_x_dia'], 2);
            $valorVar[] = round($vals['valor_var'], 2);
            $valorPerdido[] = round($vals['valor_perdido'], 2);
        }

        return [
            'fechas' => $dias,
            'rechazos' => $rechazos,
            'valor_x_dia' => $valorDia,
            'valor_var' => $valorVar,
            'valor_perdido' => $valorPerdido,
        ];
    }

    private function calcularTotalesMensuales($query): array
    {
        $records = (clone $query)->whereNotNull('fecha')->get(['fecha', 'rechazos', 'valor_x_dia', 'valor_var', 'valor_perdido', 'meta_1', 'meta_2']);
        $monthMap = [
            'enero' => 0, 'febrero' => 1, 'marzo' => 2, 'abril' => 3, 'mayo' => 4, 'junio' => 5,
            'julio' => 6, 'agosto' => 7, 'septiembre' => 8, 'octubre' => 9, 'noviembre' => 10, 'diciembre' => 11,
            'ene' => 0, 'feb' => 1, 'mar' => 2, 'abr' => 3, 'may' => 4, 'jun' => 5,
            'jul' => 6, 'ago' => 7, 'sep' => 8, 'set' => 8, 'setiembre' => 8, 'oct' => 9, 'nov' => 10, 'dic' => 11,
            '1' => 0, '2' => 1, '3' => 2, '4' => 3, '5' => 4, '6' => 5,
            '7' => 6, '8' => 7, '9' => 8, '10' => 9, '11' => 10, '12' => 11,
            '01' => 0, '02' => 1, '03' => 2, '04' => 3, '05' => 4, '06' => 5,
            '07' => 6, '08' => 7, '09' => 8,
        ];

        $totales = array_fill(0, 12, ['rechazos' => 0, 'valor_var' => 0, 'valor_perdido' => 0, 'meta_1' => 0, 'meta_2' => 0]);
        $monthNames = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

        foreach ($records as $r) {
            $idx = null;
            if ($r->fecha instanceof \DateTimeInterface) {
                $idx = (int)$r->fecha->format('n') - 1;
            } elseif ($r->mes) {
                $mStr = mb_strtolower(trim((string)$r->mes), 'UTF-8');
                $idx = $monthMap[$mStr] ?? null;
                if ($idx === null) {
                    foreach ($monthMap as $key => $i) {
                        if (str_contains($mStr, $key)) { $idx = $i; break; }
                    }
                }
            }
            if ($idx !== null && $idx >= 0 && $idx < 12) {
                $totales[$idx]['rechazos'] += (float)($r->rechazos ?? 0);
                $totales[$idx]['valor_var'] += (float)($r->valor_var ?? 0);
                $totales[$idx]['valor_perdido'] += (float)($r->valor_perdido ?? 0);
                $totales[$idx]['meta_1'] += (float)($r->meta_1 ?? 0);
                $totales[$idx]['meta_2'] += (float)($r->meta_2 ?? 0);
            }
        }

        return [
            'meses' => $monthNames,
            'rechazos' => array_map(fn($t) => round($t['rechazos'], 2), $totales),
            'valor_var' => array_map(fn($t) => round($t['valor_var'], 2), $totales),
            'valor_perdido' => array_map(fn($t) => round($t['valor_perdido'], 2), $totales),
            'meta_1' => array_map(fn($t) => round($t['meta_1'], 2), $totales),
            'meta_2' => array_map(fn($t) => round($t['meta_2'], 2), $totales),
        ];
    }

    private function categoriaCargo(?string $cargo): ?string
    {
        $cargo = mb_strtolower(trim((string) $cargo), 'UTF-8');

        if (str_contains($cargo, 'conductor') || str_contains($cargo, 'chofer') || str_contains($cargo, 'chófer')) {
            return 'conductores';
        }
        if (str_contains($cargo, 'responsable') || str_contains($cargo, 'resp.')
            || str_contains($cargo, 'jefe de reparto') || str_contains($cargo, 'supervisor')) {
            return 'responsables';
        }
        if (str_contains($cargo, 'auxiliar') || str_contains($cargo, 'asistente') || str_contains($cargo, 'ayudante')) {
            return 'auxiliares';
        }

        return null;
    }

    private function calcularIndicadoresPorCargo($query): array
    {
        $indicadores = [
            'conductores' => [],
            'responsables' => [],
            'auxiliares' => [],
        ];

        $registros = (clone $query)
            ->whereNotNull('fecha')
            ->select('nombre_completo', 'cargo', DB::raw('SUM(valor_var) as total_valor_var'))
            ->groupBy('nombre_completo', 'cargo')
            ->get();

        foreach ($registros as $registro) {
            $categoria = $this->categoriaCargo($registro->cargo);
            if ($categoria === null) {
                continue;
            }

            $indicadores[$categoria][] = [
                'nombre' => trim((string) $registro->nombre_completo) ?: '(Sin nombre)',
                'valor' => (float) ($registro->total_valor_var ?? 0),
            ];
        }

        foreach ($indicadores as &$registrosCargo) {
            usort($registrosCargo, fn ($a, $b) => $b['valor'] <=> $a['valor']);
        }
        unset($registrosCargo);

        return $indicadores;
    }

    public function index(Request $request): Response
    {
        // Si no hay filtros de fecha/mes/anio, aplicar mes actual como defecto
        $sinFiltroTemporal = !$request->filled('fecha_desde')
            && !$request->filled('fecha_hasta')
            && !$request->filled('anio')
            && !$request->has('mes');

        if ($sinFiltroTemporal) {
            // Nombres de meses en español como los guarda el sistema
            $mesesEs = [
                1 => 'Enero',    2 => 'Febrero',   3 => 'Marzo',
                4 => 'Abril',    5 => 'Mayo',       6 => 'Junio',
                7 => 'Julio',    8 => 'Agosto',     9 => 'Septiembre',
                10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
            ];
            $request->merge([
                'anio' => (int) now()->format('Y'),
                'mes'  => $mesesEs[(int) now()->format('n')],
            ]);
        }

        $centroPlan = $this->centroPlan($request);
        $query = CompensacionVariableDiaria::query();
        $this->applyFilters($query, $request);
        
        // Verificar si hay datos antes de hacer cálculos pesados
        $totalRegistros = (clone $query)->count();
        $hayDatos = $totalRegistros > 0;
        
        $data = (clone $query)->orderBy('fecha', 'desc')->orderBy('nombre_completo', 'asc')->paginate(25)->withQueryString();

        $baseQuery = clone $query;
        
        // Calcular indicadores solo si hay datos
        $indicadores = $hayDatos ? [
            'total_registros' => $totalRegistros,
            'total_rechazos' => round((float)(clone $baseQuery)->sum('rechazos'), 2),
            'total_cal_rechazos' => round((float)(clone $baseQuery)->sum('cal_rechazos'), 2),
            'total_cal_rechazos_2' => round((float)(clone $baseQuery)->sum('cal_rechazos_2'), 2),
            'total_valor_x_dia' => round((float)(clone $baseQuery)->sum('valor_x_dia'), 2),
            'total_valor_var' => round((float)(clone $baseQuery)->sum('valor_var'), 2),
            'total_valor_perdido' => round((float)(clone $baseQuery)->sum('valor_perdido'), 2),
            'total_meta_1' => round((float)(clone $baseQuery)->sum('meta_1'), 2),
            'total_meta_2' => round((float)(clone $baseQuery)->sum('meta_2'), 2),
            'prom_rechazos' => round((float)(clone $baseQuery)->avg('rechazos'), 2),
            'colaboradores_unicos' => (clone $baseQuery)->distinct('cedula')->whereNotNull('cedula')->where('cedula', '!=', '')->count('cedula'),
            'vehiculos_unicos' => (clone $baseQuery)->distinct('placa')->whereNotNull('placa')->where('placa', '!=', '')->count('placa'),
        ] : [
            'total_registros' => 0,
            'total_rechazos' => 0,
            'total_cal_rechazos' => 0,
            'total_cal_rechazos_2' => 0,
            'total_valor_x_dia' => 0,
            'total_valor_var' => 0,
            'total_valor_perdido' => 0,
            'total_meta_1' => 0,
            'total_meta_2' => 0,
            'prom_rechazos' => 0,
            'colaboradores_unicos' => 0,
            'vehiculos_unicos' => 0,
        ];

        // Calcular totales solo si hay datos
        $totalesPorDia = $hayDatos ? $this->calcularTotalesPorDia($baseQuery) : [
            'fechas' => [],
            'rechazos' => [],
            'valor_x_dia' => [],
            'valor_var' => [],
            'valor_perdido' => [],
        ];
        
        $totalesMensuales = $hayDatos ? $this->calcularTotalesMensuales($baseQuery) : [
            'meses' => ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'],
            'rechazos' => array_fill(0, 12, 0),
            'valor_var' => array_fill(0, 12, 0),
            'valor_perdido' => array_fill(0, 12, 0),
            'meta_1' => array_fill(0, 12, 0),
            'meta_2' => array_fill(0, 12, 0),
        ];
        $indicadoresPorCargo = $hayDatos ? $this->calcularIndicadoresPorCargo($baseQuery) : [
            'conductores' => [],
            'responsables' => [],
            'auxiliares' => [],
        ];

        // El catálogo de cargos se limita a registros asociados a la planeación del centro.
        $catalogoQuery = CompensacionVariableDiaria::query();
        $this->applyCentroPlanFilter($catalogoQuery, $centroPlan);
        $this->applyAreaOperativaFilter($catalogoQuery);
        $catalogos = $centroPlan ? [
            'cargos' => (clone $catalogoQuery)->distinct()
                ->whereNotNull('cargo')
                ->where('cargo', '!=', '')
                ->pluck('cargo')
                ->filter(fn($v) => $v !== null && $v !== '')
                ->unique()
                ->sort()
                ->values()
                ->toArray(),
        ] : [
            'cargos' => [],
        ];

        return Inertia::render('reparto/compensacion-variable-diaria/index', [
            'data' => $data,
            'indicadores' => $indicadores,
            'indicadores_por_cargo' => $indicadoresPorCargo,
            'totales_por_dia' => $totalesPorDia,
            'totales_mensuales' => $totalesMensuales,
            'filters' => $request->only([
                'fecha_desde', 'fecha_hasta', 'anio', 'mes',
                'cedula', 'nombre_completo', 'buscar_colaborador', 'cargo', 'placa', 'transporte', 'rr'
            ]) + ['centro_plan' => $centroPlan ?? ''],
            'catalogos' => $catalogos,
            'hay_datos' => $hayDatos,
        ]);
    }

    public function importar(Request $request, CompensacionVariableDiariaImportService $service): RedirectResponse
    {
        $anio = $request->filled('anio') ? (int) $request->input('anio') : null;
        $mes  = $request->filled('mes')  ? (int) $request->input('mes')  : null;

        $resultado = $service->calcularDesdeEventos($anio, $mes);

        $periodo = $resultado['periodo'] ?? now()->locale('es')->isoFormat('MMMM YYYY');
        if ($resultado['total_procesados'] > 0) {
            $mensaje = "✓ Compensación calculada para {$periodo}: {$resultado['registros_creados']} registros nuevos y {$resultado['registros_actualizados']} actualizados ({$resultado['total_procesados']} eventos procesados).";
        } else {
            $mensaje = "No se encontraron eventos de tripulación para {$periodo}. Verifica que existan datos cargados en ese período.";
        }

        $mesNombre = null;
        if (isset($resultado['mes'])) {
            $meses = [
                1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
                5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
                9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
            ];
            $mesNombre = $meses[(int) $resultado['mes']] ?? null;
        }

        return redirect()->route('reparto.compensacion-variable-diaria.index', [
            'anio' => $resultado['anio'] ?? null,
            'mes'  => $mesNombre,
            'centro_plan' => $this->centroPlan($request),
        ])->with('status', [
            'message' => $mensaje,
            'type'    => $resultado['total_procesados'] > 0 ? 'success' : 'error',
        ]);
    }

    public function detalle(Request $request, string $id): JsonResponse
    {
        $centro = $this->centroPlan($request);
        if ($centro === null) {
            return response()->json(['error' => 'Debe seleccionar UC o UD'], 422);
        }

        $query = CompensacionVariableDiaria::whereKey($id);
        $this->applyCentroPlanFilter($query, $centro);
        $this->applyAreaOperativaFilter($query);
        $registro = $query->first();
        if (!$registro) {
            return response()->json(['error' => 'Registro no encontrado'], 404);
        }

        $cedula = $registro->cedula;
        $historial = [];
        if ($cedula) {
            $historialQuery = CompensacionVariableDiaria::where('cedula', $cedula)
                ->when($registro->anio, fn ($q) => $q->where('anio', $registro->anio));
            $this->applyCentroPlanFilter($historialQuery, $centro);
            $this->applyAreaOperativaFilter($historialQuery);
            $historial = $historialQuery->orderBy('fecha', 'desc')->get();
        }

        return response()->json([
            'registro' => $registro,
            'historial' => $historial,
        ]);
    }

    public function limpiar(): RedirectResponse
    {
        CompensacionVariableDiaria::truncate();
        return redirect()->route('reparto.compensacion-variable-diaria.index')
            ->with('status', ['message' => 'Se han limpiado todos los datos de Compensación Variable Diaria.', 'type' => 'success']);
    }

    public function exportar(Request $request): StreamedResponse
    {
        $centroInput = $request->input('centro_plan');
        $centroInput = is_string($centroInput) ? strtoupper(trim($centroInput)) : '';
        $request->merge(['centro_plan' => $centroInput]);
        $request->validate([
            'centro_plan' => ['required', 'in:UC,UD'],
        ]);

        $query = CompensacionVariableDiaria::query();
        $this->applyFilters($query, $request);

        $filename = 'compensacion_variable_diaria_' . date('Y-m-d_H-i') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        $callback = function () use ($query) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, [
                'FECHA', 'AÑO', 'MES', 'PLACA', 'TRANSPORTE', 'RR', 'CEDULA',
                'NOMBRE COMPLETO', 'CARGO', 'RECHAZOS', 'CAL-RECHAZOS', 'CAL-RECHAZOS2',
                'VALOR X DIA', 'VALOR VAR', 'VALOR PERDIDO', '%VARIABLE', '%VARIABLENOCUM',
                'META 1', 'META 2'
            ]);
            $query->chunk(200, function ($rows) use ($file) {
                foreach ($rows as $r) {
                    fputcsv($file, [
                        $r->fecha instanceof \DateTimeInterface ? $r->fecha->format('Y-m-d') : $r->fecha,
                        $r->anio, $r->mes, $r->placa, $r->transporte, $r->rr, $r->cedula,
                        $r->nombre_completo, $r->cargo, $r->rechazos, $r->cal_rechazos, $r->cal_rechazos_2,
                        $r->valor_x_dia, $r->valor_var, $r->valor_perdido,
                        $r->porcentaje_variable, $r->porcentaje_variable_no_cum,
                        $r->meta_1, $r->meta_2
                    ]);
                }
            });
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
