<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\Seguridad\Colaborador;
use App\Services\Gente\AusentismoPlaneacionService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AusentismoController extends Controller
{
    public function index(Request $request, AusentismoPlaneacionService $service): Response
    {
        [$mes, $anio] = $this->periodoSeleccionado($request);
        $search = $request->string('search')->trim()->toString();

        $colaboradores = Colaborador::query()
            ->where('is_active', true)
            ->whereRaw("LOWER(TRIM(COALESCE(area, ''))) = 'operativa'")
            ->get(['id', 'cedula', 'codigo_qr_skap', 'nombres', 'apellidos', 'cargo', 'area', 'centro']);

        $programacion = $service->calcularPorPeriodo($colaboradores, $mes, $anio);
        $checklists = ChecklistPlanPremiacion::query()
            ->whereIn('colaborador_id', $colaboradores->pluck('id'))
            ->where('mes', $mes)
            ->where('anio', $anio)
            ->get()
            ->keyBy('colaborador_id');

        $filas = $colaboradores
            ->filter(function (Colaborador $colaborador) use ($programacion, $checklists) {
                $centro = mb_strtoupper(trim((string) $colaborador->centro), 'UTF-8');
                if ($centro === 'UC') {
                    return true;
                }

                if ($centro !== '') {
                    return false;
                }

                $checklist = $checklists->get($colaborador->id);
                return ! empty($programacion[$colaborador->id]['fechas_programadas'])
                    || (bool) ($checklist?->ausentismo_manualizado ?? false);
            })
            ->map(function (Colaborador $colaborador) use ($programacion, $checklists) {
                $calculado = $programacion[$colaborador->id] ?? [
                    'fechas_programadas' => [],
                    'fechas_sin_entrada' => [],
                    'calculado_ok' => true,
                ];
                $checklist = $checklists->get($colaborador->id);
                $esManual = (bool) ($checklist?->ausentismo_manualizado ?? false);
                $estadoOk = $esManual
                    ? (bool) $checklist->ausentismo_ok
                    : $calculado['calculado_ok'];

                return [
                    'id' => (int) $colaborador->id,
                    'cedula' => $colaborador->cedula,
                    'nombre_completo' => trim("{$colaborador->nombres} {$colaborador->apellidos}"),
                    'cargo' => $colaborador->cargo,
                    'fechas_programadas' => $calculado['fechas_programadas'],
                    'fechas_sin_entrada' => $calculado['fechas_sin_entrada'],
                    'estado_ok' => $estadoOk,
                    'estado_label' => $estadoOk ? '100%' : '0%',
                    'es_manual' => $esManual,
                    'observacion' => $esManual ? $checklist->ausentismo_observacion : null,
                ];
            })
            ->filter(function (array $fila) use ($search) {
                if ($search === '') {
                    return true;
                }

                $texto = mb_strtolower(implode(' ', [
                    $fila['nombre_completo'],
                    $fila['cedula'] ?? '',
                    $fila['cargo'] ?? '',
                ]), 'UTF-8');

                return str_contains($texto, mb_strtolower($search, 'UTF-8'));
            })
            ->sortBy('nombre_completo')
            ->values();

        return Inertia::render('gente/ausentismo/index', [
            'colaboradores' => $filas,
            'filters' => [
                'mes' => $mes,
                'anio' => $anio,
                'search' => $search,
            ],
            'puede_editar' => $request->user()?->hasAnyRole(['Administrador', 'Gente']) ?? false,
        ]);
    }

    public function actualizar(Request $request, AusentismoPlaneacionService $service): RedirectResponse
    {
        abort_unless($request->user()?->hasAnyRole(['Administrador', 'Gente']), 403);

        $validated = $request->validate([
            'colaborador_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'manual' => ['required', 'boolean'],
            'ausentismo_ok' => ['required_if:manual,1', 'boolean'],
            'ausentismo_observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->esPeriodoFuturo($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'No se permiten cambios en períodos futuros.']);
        }

        $colaborador = Colaborador::query()
            ->whereKey($validated['colaborador_id'])
            ->where('is_active', true)
            ->whereRaw("LOWER(TRIM(COALESCE(area, ''))) = 'operativa'")
            ->firstOrFail();

        $programacion = $service->calcularPorPeriodo(collect([$colaborador]), $validated['mes'], $validated['anio']);
        $fechasProgramadas = $programacion[$colaborador->id]['fechas_programadas'] ?? [];
        $centro = mb_strtoupper(trim((string) $colaborador->centro), 'UTF-8');
        $checklist = ChecklistPlanPremiacion::query()
            ->where('colaborador_id', $colaborador->id)
            ->where('mes', $validated['mes'])
            ->where('anio', $validated['anio'])
            ->first();

        abort_unless(
            $centro === 'UC'
                || ($centro === '' && ($fechasProgramadas !== [] || (bool) ($checklist?->ausentismo_manualizado ?? false))),
            403
        );

        $calculadoOk = $programacion[$colaborador->id]['calculado_ok'] ?? true;
        $record = $checklist ?? ChecklistPlanPremiacion::firstOrNew([
            'colaborador_id' => $colaborador->id,
            'mes' => $validated['mes'],
            'anio' => $validated['anio'],
        ]);

        $esManual = $request->boolean('manual');
        $record->ausentismo_ok = $esManual
            ? $request->boolean('ausentismo_ok')
            : $calculadoOk;
        $record->ausentismo_manualizado = $esManual;
        $record->ausentismo_observacion = $esManual && filled($validated['ausentismo_observacion'] ?? null)
            ? trim($validated['ausentismo_observacion'])
            : null;
        $record->updated_by = $request->user()?->id;
        $record->save();

        return back()->with('success', $esManual
            ? 'El ausentismo manual fue guardado.'
            : 'El ausentismo volvió al cálculo de Planeación y GeoVictoria.');
    }

    /**
     * @return array{int, int}
     */
    private function periodoSeleccionado(Request $request): array
    {
        $mes = $request->integer('mes') ?: (int) now()->month;
        $anio = $request->integer('anio') ?: (int) now()->year;
        abort_if($mes < 1 || $mes > 12 || $anio < 2000 || $anio > 2100, 404);

        if ($this->esPeriodoFuturo($mes, $anio)) {
            return [(int) now()->month, (int) now()->year];
        }

        return [$mes, $anio];
    }

    private function esPeriodoFuturo(int $mes, int $anio): bool
    {
        $hoy = Carbon::today();

        return $anio > $hoy->year || ($anio === $hoy->year && $mes > $hoy->month);
    }
}
