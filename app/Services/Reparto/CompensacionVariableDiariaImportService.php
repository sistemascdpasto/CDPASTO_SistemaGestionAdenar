<?php

namespace App\Services\Reparto;

use App\Models\Gente\Cargo;
use App\Models\Reparto\CompensacionVariableDiaria;
use App\Models\Reparto\EventosTripulacion;
use App\Models\Seguridad\Colaborador;
use Illuminate\Support\Facades\Log;

/**
 * Calcula la Compensación Variable Diaria directamente desde
 * la tabla eventos_tripulacion — sin necesidad de subir un Excel.
 *
 * El campo rechazos en eventos_tripulacion es un porcentaje
 * (ej: 2 = 2%) que se evalúa contra las metas de la CVD.
 *
 * El valor mensual por cargo se configura en la tabla `cargos`
 * (campo valor_cvd) desde Configuración de colaboradores.
 *
 * Reglas de cálculo:
 *   valor_x_dia = cargos.valor_cvd / 26
 *
 *   Porcentaje de rechazos        → % ganado
 *     < 2.0%                      → 100%
 *     >= 2.0% y < 2.4%            → 80%
 *     >= 2.4%                     → 0%
 *
 *   valor_var     = valor_x_dia × porcentaje_ganado
 *   valor_perdido = valor_x_dia − valor_var
 *   % variable   = (valor_var / valor_x_dia) × 100
 */
class CompensacionVariableDiariaImportService
{
    private const META_1_PCT = 2.0;   // rechazos < 2.0% → gana el 100%
    private const META_2_PCT = 2.4;   // rechazos < 2.4% → gana el 80%

    private const MESES_ES = [
        1 => 'Enero',    2 => 'Febrero',   3 => 'Marzo',
        4 => 'Abril',    5 => 'Mayo',      6 => 'Junio',
        7 => 'Julio',    8 => 'Agosto',    9 => 'Septiembre',
        10 => 'Octubre', 11 => 'Noviembre',12 => 'Diciembre',
    ];

    /**
     * Sincroniza la tabla compensaciones_variables_diarias desde eventos_tripulacion.
     * Calcula el mes/año indicado. Si no se envía parámetro, usa el mes actual.
     *
     * @param int|null $anio  Año a calcular (ej: 2026). Si null → año actual.
     * @param int|null $mes   Mes a calcular (1-12). Si null → mes actual.
     */
    public function calcularDesdeEventos(?int $anio = null, ?int $mes = null): array
    {
        set_time_limit(600);
        ini_set('memory_limit', '512M');

        // Validar y normalizar mes/año. Si faltan, usar el momento actual.
        $hoy = now();
        $anio = $anio > 0 ? $anio : (int) $hoy->format('Y');
        $mes  = ($mes >= 1 && $mes <= 12) ? $mes : (int) $hoy->format('n');

        $fechaDesde = \Carbon\Carbon::create($anio, $mes, 1)->startOfMonth()->format('Y-m-d');
        $fechaHasta = \Carbon\Carbon::create($anio, $mes, 1)->endOfMonth()->format('Y-m-d');
        $mesNombre  = self::MESES_ES[$mes] ?? "Mes {$mes}";
        $periodo    = "{$mesNombre} {$anio}";

        // ── Lookup colaboradores (una sola query, nombre + cargo oficial) ───────
        $colaboradores = Colaborador::whereNotNull('cedula')
            ->where('cedula', '!=', '')
            ->whereRaw("UPPER(TRIM(COALESCE(area, ''))) = ?", ['OPERATIVA'])
            ->get(['cedula', 'nombres', 'apellidos', 'cargo'])
            ->mapWithKeys(fn($c) => [
                trim((string) $c->cedula) => [
                    'nombre' => trim(trim((string)($c->nombres ?? '')) . ' ' . trim((string)($c->apellidos ?? ''))),
                    'cargo'  => mb_strtoupper(trim((string)($c->cargo ?? '')), 'UTF-8'),
                ]
            ])
            ->toArray();

        // ── Lookup valor CVD por cargo (una sola query) ───────────────────────
        // Mapa: CARGO_EN_MAYÚSCULAS → valor_cvd (int|null)
        // El cargo de eventos_tripulacion viene de la planeación. Se normaliza
        // a mayúsculas en ambos lados para comparación exacta (ej: "conductor"
        // o "CONDUCTOR" → coincide con "CONDUCTOR" en la tabla cargos).
        $valorCvdPorCargo = Cargo::whereNotNull('valor_cvd')
            ->whereRaw("UPPER(TRIM(COALESCE(area, ''))) = ?", ['OPERATIVA'])
            ->pluck('valor_cvd', 'nombre')
            ->mapWithKeys(fn($valor, $nombre) => [
                mb_strtoupper(trim((string) $nombre), 'UTF-8') => (int) $valor,
            ])
            ->toArray();

        // ── Query base sobre eventos operativos asociados a un centro ─────────
        $this->limpiarRegistrosNoOperativos();

        $query = EventosTripulacion::whereNotNull('documento')
            ->whereIn('centro', ['UC', 'UD'])
            ->where('documento', '!=', '')
            ->whereNotNull('fecha')
            ->whereNotNull('rechazos')
            ->where('fecha', '>=', $fechaDesde)
            ->where('fecha', '<=', $fechaHasta)
            ->whereExists(function ($subquery) {
                $subquery->selectRaw('1')
                    ->from('colaboradores')
                    ->whereColumn('colaboradores.cedula', 'eventos_tripulacion.documento')
                    ->whereNull('colaboradores.deleted_at')
                    ->whereRaw("UPPER(TRIM(COALESCE(colaboradores.area, ''))) = ?", ['OPERATIVA']);
            });

        $totalProcesados  = 0;
        $registrosCreados = 0;
        $registrosActualizados = 0;
        $now = now()->toDateTimeString();

        // ── Procesar en lotes ──────────────────────────────────────────────────
        $query->orderBy('fecha')->chunk(500, function ($eventos) use (
            $colaboradores, $valorCvdPorCargo, &$totalProcesados, &$registrosCreados, &$registrosActualizados, $now
        ) {
            $batch = [];

            foreach ($eventos as $evento) {
                $cedula = trim((string) ($evento->documento ?? ''));
                $colaborador = $colaboradores[$cedula] ?? null;
                if (!$colaborador) {
                    continue;
                }

                $fecha  = $evento->fecha instanceof \DateTimeInterface
                    ? $evento->fecha->format('Y-m-d')
                    : (string) $evento->fecha;

                // rechazos en eventos_tripulacion es decimal = porcentaje directo (ej: 3.50 = 3.50%)
                $rechazosPct = (float) ($evento->rechazos ?? 0);

                // Año y mes desde la fecha
                $anioVal = (int) date('Y', strtotime($fecha));
                $mesNum  = (int) date('n', strtotime($fecha));
                $mesVal  = self::MESES_ES[$mesNum] ?? null;

                // Nombre: tabla colaboradores (nombre oficial) > evento
                $nombreCompleto = $colaborador['nombre'] ?? $evento->nombre ?? null;

                // Cargo: se usa el cargo oficial del colaborador (tabla colaboradores)
                // porque el evento puede traer variantes como "CONDUCTOR DE REPARTO"
                // mientras que en colaboradores siempre está el nombre canónico, ej: "CONDUCTOR".
                // Si el colaborador no existe en la tabla, se usa el cargo del evento como fallback.
                $cargoUpper = Cargo::nombreCanonico($colaborador['cargo'] ?? null)
                    ?? Cargo::nombreCanonico($evento->cargo);
                // cargo para guardar en el registro (se muestra en la tabla)
                $cargo = $cargoUpper ?: (string) $evento->cargo;
                $valorMensual = $valorCvdPorCargo[$cargoUpper] ?? null;
                $valorXDia = $valorMensual !== null && $valorMensual > 0
                    ? round($valorMensual / 26, 2)
                    : 0.0;

                if ($valorXDia <= 0) {
                    Log::warning("CVD: cargo sin valor_cvd configurado", [
                        'cedula'         => $cedula,
                        'fecha'          => $fecha,
                        'cargo'          => $cargo,
                        'cargos_config'  => array_keys($valorCvdPorCargo),
                    ]);
                }

                // ── Cálculo según porcentaje de rechazos ──────────────────────
                //   < 2.0%  → 100% (porcentaje_ganado = 1.0)
                //   < 2.4%  →  80% (porcentaje_ganado = 0.8)
                //   >= 2.4% →   0% (porcentaje_ganado = 0.0)
                if ($rechazosPct < self::META_1_PCT) {
                    $porcentajeGanado = 1.0;
                } elseif ($rechazosPct < self::META_2_PCT) {
                    $porcentajeGanado = 0.8;
                } else {
                    $porcentajeGanado = 0.0;
                }

                $valorVar     = round($valorXDia * $porcentajeGanado, 2);
                $valorPerdido = round($valorXDia - $valorVar, 2);
                $pctVariable  = $valorXDia > 0 ? round(($valorVar / $valorXDia) * 100, 1) . '%' : '0%';
                $pctNoCum     = $valorXDia > 0 ? round(($valorPerdido / $valorXDia) * 100, 1) . '%' : '0%';

                // meta_1 = valor que ganaría si rechazos < 2.0% (100% del valor diario)
                // meta_2 = valor que ganaría si rechazos < 2.4% (80% del valor diario)
                $meta1Valor = round($valorXDia * 1.0, 2);
                $meta2Valor = round($valorXDia * 0.8, 2);

                $batch[] = [
                    'cedula'                     => $cedula,
                    'fecha'                      => $fecha,
                    'centro'                     => $evento->centro,
                    'anio'                       => $anioVal,
                    'mes'                        => $mesVal,
                    'placa'                      => $evento->placa,
                    'transporte'                 => $evento->doc_transporte,
                    'nombre_completo'            => $nombreCompleto,
                    'cargo'                      => $cargo,
                    'rechazos'                   => $rechazosPct,
                    'cal_rechazos'               => $porcentajeGanado,
                    'cal_rechazos_2'             => 0.0,
                    'valor_x_dia'                => $valorXDia,
                    'valor_var'                  => $valorVar,
                    'valor_perdido'              => $valorPerdido,
                    'porcentaje_variable'        => $pctVariable,
                    'porcentaje_variable_no_cum' => $pctNoCum,
                    'meta_1'                     => $meta1Valor,
                    'meta_2'                     => $meta2Valor,
                    'created_at'                 => $now,
                    'updated_at'                 => $now,
                ];
            }

            if (!empty($batch)) {
                [$ins, $upd] = $this->flushBatch($batch);
                $registrosCreados      += $ins;
                $registrosActualizados += $upd;
                $totalProcesados       += count($batch);
            }
        });

        Log::info("CVD: Sincronización completada para {$periodo}. Creados: {$registrosCreados}, Actualizados: {$registrosActualizados}");

        return [
            'total_procesados'      => $totalProcesados,
            'registros_creados'     => $registrosCreados,
            'registros_actualizados'=> $registrosActualizados,
            'periodo'               => $periodo,
            'anio'                  => $anio,
            'mes'                   => $mes,
            'fecha_desde'           => $fechaDesde,
            'fecha_hasta'           => $fechaHasta,
        ];
    }

    // ── Upsert por (cedula, fecha, centro) ────────────────────────────────────

    private function flushBatch(array $batch): array
    {
        $antes = CompensacionVariableDiaria::count();

        CompensacionVariableDiaria::upsert(
            $batch,
            ['cedula', 'fecha', 'centro'],
            [
                'anio', 'mes', 'placa', 'transporte',
                'nombre_completo', 'cargo', 'rechazos',
                'cal_rechazos', 'cal_rechazos_2',
                'valor_x_dia', 'valor_var', 'valor_perdido',
                'porcentaje_variable', 'porcentaje_variable_no_cum',
                'meta_1', 'meta_2', 'updated_at',
            ]
        );

        $despues      = CompensacionVariableDiaria::count();
        $insertados   = max(0, $despues - $antes);
        $actualizados = max(0, count($batch) - $insertados);

        return [$insertados, $actualizados];
    }

    private function limpiarRegistrosNoOperativos(): void
    {
        $colaboradoresOperativos = Colaborador::query()
            ->select('cedula')
            ->whereNotNull('cedula')
            ->where('cedula', '!=', '')
            ->whereRaw("UPPER(TRIM(COALESCE(area, ''))) = ?", ['OPERATIVA']);

        CompensacionVariableDiaria::query()
            ->where(fn ($query) => $query
                ->whereNull('cedula')
                ->orWhere('cedula', '')
                ->orWhereNull('centro')
                ->orWhereNotIn('centro', ['UC', 'UD'])
                ->orWhereNotIn('cedula', $colaboradoresOperativos))
            ->delete();
    }
}
