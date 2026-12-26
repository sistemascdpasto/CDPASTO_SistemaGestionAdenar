<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\ChecklistPlanPremiacion;
use App\Models\Gente\PlanPremiacionGenteConfiguracion;
use App\Models\Seguridad\Colaborador;
use App\Services\Gente\AusentismoPlaneacionService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AusentismoController extends Controller
{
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

        if ($this->periodoNoPermitido($validated['mes'], $validated['anio'])) {
            return back()->withErrors(['mes' => 'Plan Premiación solo permite períodos desde octubre de 2026 hasta el mes actual.']);
        }

        $colaborador = Colaborador::query()
            ->whereKey($validated['colaborador_id'])
            ->where('is_active', true)
            ->whereRaw("LOWER(TRIM(COALESCE(area, ''))) = 'operativa'")
            ->firstOrFail();

        $programacion = $service->calcularPorPeriodo(collect([$colaborador]), $validated['mes'], $validated['anio']);
        $fechasProgramadas = $programacion[$colaborador->id]['fechas_programadas'] ?? [];
        $centro = mb_strtoupper(trim((string) $colaborador->centro), 'UTF-8');
        $modoGente = $centro === 'UC' ? PlanPremiacionGenteConfiguracion::query()
            ->where('centro', 'UC')
            ->where('mes', $validated['mes'])
            ->where('anio', $validated['anio'])
            ->value('modo_gente') : null;
        if ($modoGente === PlanPremiacionGenteConfiguracion::MODO_AUTOMATICO
            || ($modoGente === PlanPremiacionGenteConfiguracion::MODO_MANUAL && ! $request->boolean('manual'))) {
            return back()->withErrors(['modo_gente' => 'El modo de Gente seleccionado no permite este cambio individual.']);
        }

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

    private function periodoNoPermitido(int $mes, int $anio): bool
    {
        $hoy = Carbon::today();

        $anioInicio = (int) config('plan-premiacion.anio_inicio');
        $mesInicio = (int) config('plan-premiacion.mes_inicio');

        return $anio < $anioInicio
            || ($anio === $anioInicio && $mes < $mesInicio)
            || $anio > $hoy->year
            || ($anio === $hoy->year && $mes > $hoy->month);
    }
}
