<?php

namespace App\Services\Gente;

use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ContratoProrroga;
use App\Models\Seguridad\Colaborador;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ContratoVigenciaService
{
    private const CAMPOS_FECHA_PRORROGA = ['fecha_anterior', 'fecha_inicio', 'fecha_nueva'];

    /* -----------------------------------------------------------------
     |  Consulta
     | ----------------------------------------------------------------- */

    /**
     * @return array{estado: string, dias_para_vencimiento: int|null}
     */
    public function calcularEstadoVigencia(
        CarbonInterface|string|null $fechaFin,
        bool $finalizado = false,
        bool $inactivo = false,
    ): array {
        $dias = $fechaFin
            ? (int) Carbon::today()->diffInDays(Carbon::parse($fechaFin)->startOfDay(), false)
            : null;

        $estado = match (true) {
            $finalizado => 'finalizado',
            // Colaborador desactivado manualmente sin finalización formal: no
            // debe mostrarse como "vencido" sino como "inactivo".
            $inactivo => 'inactivo',
            $dias === null => 'sin_fecha',
            $dias < 0 => 'vencido',
            $dias <= (int) config('gente.dias_alerta_vencimiento_contrato', 35) => 'por_vencer',
            default => 'vigente',
        };

        return ['estado' => $estado, 'dias_para_vencimiento' => $dias];
    }

    /**
     * Contrato actual = el activo más reciente; si no hay ninguno activo
     * (colaborador desactivado), el último del historial. Una sola consulta.
     */
    public function contratoActual(Colaborador $colaborador): ?ColaboradorContrato
    {
        return $colaborador->contratos()->reorder()
            ->orderByRaw("estado = 'activo' desc")
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();
    }

    public function fechaLimiteNuevoContrato(
        Colaborador $colaborador,
        ?ColaboradorContrato $contratoAnterior = null,
    ): ?CarbonInterface {
        $contratoAnterior ??= $colaborador->contratos()->reorder()
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();

        if (! $contratoAnterior) {
            return null;
        }

        $fechaFinContrato = $this->fechaRetiro($contratoAnterior);
        $fechaFinalizacion = $this->fechaFinalizacionReal($contratoAnterior);

        if ($fechaFinContrato && $fechaFinalizacion) {
            $fechaFinContrato = Carbon::parse($fechaFinContrato)->startOfDay();
            $fechaFinalizacion = Carbon::parse($fechaFinalizacion)->startOfDay();

            return $fechaFinalizacion->lessThanOrEqualTo($fechaFinContrato)
                ? $fechaFinalizacion
                : $fechaFinContrato;
        }

        $fechaLimite = $fechaFinalizacion ?? $fechaFinContrato;

        return $fechaLimite ? Carbon::parse($fechaLimite)->startOfDay() : null;
    }

    public function contratoParaFechaCargo(
        Colaborador $colaborador,
        CarbonInterface|string $fecha,
    ): ?ColaboradorContrato {
        $fecha = Carbon::parse($fecha)->startOfDay();

        foreach ($colaborador->contratos()->with('prorrogas')->reorder()
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->get() as $contrato) {
            foreach ($contrato->prorrogas as $prorroga) {
                if ($prorroga->tipo !== 'prorroga') {
                    continue;
                }

                $desde = $prorroga->fecha_anterior?->startOfDay();
                $hasta = $prorroga->fecha_nueva?->startOfDay();

                if ($desde && $hasta && $fecha >= $desde && $fecha <= $hasta) {
                    return $contrato;
                }
            }

            $desde = $contrato->fecha_inicio?->startOfDay();
            $hasta = $contrato->fecha_fin?->startOfDay();

            if (
                ($desde === null || $fecha->greaterThanOrEqualTo($desde))
                && ($hasta === null || $fecha->lessThanOrEqualTo($hasta))
            ) {
                return $contrato;
            }
        }

        return null;
    }

    public function fechaFinMaximaHistorialCargo(ColaboradorContrato $contrato): ?CarbonInterface
    {
        $fechaFinContrato = $this->fechaRetiro($contrato);
        $fechaFinalizacion = $this->fechaFinalizacionReal($contrato);

        if ($fechaFinContrato && $fechaFinalizacion) {
            $fechaFinContrato = Carbon::parse($fechaFinContrato)->startOfDay();
            $fechaFinalizacion = Carbon::parse($fechaFinalizacion)->startOfDay();

            return $fechaFinalizacion->greaterThan($fechaFinContrato)
                ? $fechaFinalizacion
                : $fechaFinContrato;
        }

        $fechaLimite = $fechaFinalizacion ?? $fechaFinContrato;

        return $fechaLimite ? Carbon::parse($fechaLimite)->startOfDay() : null;
    }

    public function cantidadProrrogas(Colaborador $colaborador, ?ColaboradorContrato $contrato = null): int
    {
        $contrato ??= $this->contratoActual($colaborador);

        return $colaborador->prorrogas()
            ->where('tipo', 'prorroga')
            ->when(
                $contrato,
                fn (Builder|Relation $query) => $query->where('contrato_id', $contrato->id),
                fn (Builder|Relation $query) => $query->whereNull('contrato_id'),
            )
            ->count();
    }

    public function esAprendiz(Colaborador $colaborador, ?ColaboradorContrato $contrato = null): bool
    {
        $contrato ??= $this->contratoActual($colaborador);

        return $contrato
            ? $contrato->esAprendiz()
            : Str::contains(Str::upper($colaborador->tipo_contrato.' '.$colaborador->tipo_contrato_otro), 'APRENDIZ');
    }

    /* -----------------------------------------------------------------
     |  Ciclo de vida del contrato
     | ----------------------------------------------------------------- */

    /** @param  array<string, mixed>  $attributes */
    public function crearContratoActual(Colaborador $colaborador, array $attributes): ColaboradorContrato
    {
        return DB::transaction(function () use ($colaborador, $attributes): ColaboradorContrato {
            $colaborador = $this->bloquearColaborador($colaborador);
            $this->validarRangoContrato($attributes);

            if (blank($attributes['tipo_contrato'] ?? null)) {
                throw ValidationException::withMessages([
                    'tipo_contrato' => 'Seleccione el tipo de contrato para registrar sus fechas.',
                ]);
            }

            $contratoActivo = $colaborador->contratos()->reorder()
                ->where('estado', 'activo')
                ->lockForUpdate()
                ->first();

            $contratoAnterior = $colaborador->contratos()->reorder()
                ->lockForUpdate()
                ->orderByDesc('fecha_inicio')
                ->orderByDesc('id')
                ->first();

            if ($contratoAnterior) {
                $fechaLimite = $this->fechaLimiteNuevoContrato($colaborador, $contratoAnterior);
                if (! $fechaLimite) {
                    throw ValidationException::withMessages([
                        'nuevo_fecha_inicio' => 'El contrato anterior debe tener fecha fin o fecha real de finalización para registrar otro.',
                    ]);
                }

                if (Carbon::parse($attributes['fecha_inicio'])->startOfDay()->lessThanOrEqualTo($fechaLimite)) {
                    throw ValidationException::withMessages([
                        'nuevo_fecha_inicio' => 'El nuevo contrato debe iniciar después de la fecha límite del contrato anterior.',
                    ]);
                }

                if ($contratoActivo && ! $contratoActivo->is($contratoAnterior)) {
                    throw ValidationException::withMessages([
                        'nuevo_fecha_inicio' => 'Finalice el contrato actual antes de registrar otro.',
                    ]);
                }

                if ($contratoActivo) {
                    $contratoActivo->update(['estado' => 'finalizado']);
                }
            } elseif ($contratoActivo) {
                throw ValidationException::withMessages([
                    'nuevo_fecha_inicio' => 'Finalice el contrato actual antes de registrar otro.',
                ]);
            }

            $contrato = $colaborador->contratos()->create([...$attributes, 'estado' => 'activo']);

            $this->sincronizarColaborador($colaborador, $contrato);

            return $contrato;
        });
    }

    /** Finaliza el contrato sin reemplazar su fecha de vencimiento contractual. */
    public function finalizarContrato(
        Colaborador $colaborador,
        ColaboradorContrato $contrato,
        CarbonInterface|string|null $fechaFinalizacion = null,
        ?string $motivo = null,
        ?int $registradoPor = null,
        array $datosFinalizacion = [],
    ): void
    {
        DB::transaction(function () use ($colaborador, $contrato, $fechaFinalizacion, $motivo, $registradoPor, $datosFinalizacion): void {
            $colaborador = $this->bloquearColaborador($colaborador);
            $contrato = $this->bloquearContrato($colaborador, $contrato);
            if (! $fechaFinalizacion) {
                throw ValidationException::withMessages([
                    'fecha_finalizacion' => 'La fecha real de finalización es obligatoria.',
                ]);
            }

            if (
                $contrato->estado !== 'activo'
                || $contrato->fecha_finalizacion !== null
                || $contrato->prorrogas()->where('tipo', 'finalizacion')->exists()
            ) {
                throw ValidationException::withMessages([
                    'fecha_finalizacion' => 'El contrato no está activo o ya fue finalizado.',
                ]);
            }

            $fechaFinalizacion = Carbon::parse($fechaFinalizacion)->startOfDay();
            if ($fechaFinalizacion->greaterThan(Carbon::today())) {
                throw ValidationException::withMessages([
                    'fecha_finalizacion' => 'La fecha real de finalización no puede ser futura.',
                ]);
            }

            if ($contrato->fecha_inicio && $fechaFinalizacion->lessThan($contrato->fecha_inicio->startOfDay())) {
                throw ValidationException::withMessages([
                    'fecha_finalizacion' => 'La fecha real de finalización no puede ser anterior al inicio del contrato.',
                ]);
            }

            $registradoEnFinalizacion = $datosFinalizacion['registrado_por'] ?? $registradoPor;
            if (! $registradoEnFinalizacion) {
                throw ValidationException::withMessages([
                    'registrado_por' => 'El usuario que registra la finalización es obligatorio.',
                ]);
            }

            $contrato->update([
                'estado' => 'finalizado',
                'fecha_finalizacion' => $fechaFinalizacion,
            ]);
            $colaborador->update(['is_active' => false]);
            $colaborador->user?->update(['is_active' => false]);
            $colaborador->prorrogas()->create([
                'contrato_id' => $contrato->id,
                'registrado_por' => $registradoEnFinalizacion,
                'fecha_anterior' => $datosFinalizacion['fecha_anterior'] ?? $this->fechaRetiro($contrato) ?? $fechaFinalizacion,
                'fecha_nueva' => $fechaFinalizacion,
                'tipo' => 'finalizacion',
                'observaciones' => $datosFinalizacion['observaciones'] ?? $motivo,
                'documento_path' => $datosFinalizacion['documento_path'] ?? null,
                'documento_nombre' => $datosFinalizacion['documento_nombre'] ?? null,
            ]);

            $colaborador->cargos()
                ->where('estado', 'ACTIVO')
                ->whereNull('fecha_fin')
                ->where(fn (Builder $query) => $query
                    ->whereNull('fecha_inicio')
                    ->orWhere('fecha_inicio', '<=', $fechaFinalizacion))
                ->get()
                ->each(fn ($cargo) => $cargo->update([
                    'fecha_fin' => $fechaFinalizacion->toDateString(),
                    'estado' => 'INACTIVO',
                ]));

            if ($registradoPor !== null) {
                $colaborador->activacionHistorial()->create([
                    'is_active' => false,
                    'tipo' => 'finalizacion_contrato',
                    'fecha' => now(),
                    'motivo' => $motivo ?: 'Finalización de contrato',
                    'observaciones' => 'Colaborador desactivado automáticamente por finalización de contrato.',
                    'user_id' => $registradoPor,
                ]);
            }

            $this->sincronizarColaborador($colaborador);
        });
    }

    /**
     * Actualiza un contrato y desplaza solo sus prórrogas según el cambio en
     * la fecha de inicio (o de fin cuando el inicio no cambia).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function actualizarContrato(Colaborador $colaborador, ColaboradorContrato $contrato, array $attributes): void
    {
        DB::transaction(function () use ($colaborador, $contrato, $attributes): void {
            $colaborador = $this->bloquearColaborador($colaborador);
            $contrato = $this->bloquearContrato($colaborador, $contrato);

            if (
                array_key_exists('fecha_inicio', $attributes)
                && blank($attributes['fecha_inicio'])
                && $this->contratoActual($colaborador)?->is($contrato)
            ) {
                $contrato->forceDelete();
                $this->sincronizarColaborador($colaborador);

                return;
            }

            $this->validarRangoContrato($attributes, $contrato);
            $inicioAnterior = $contrato->fecha_inicio;
            $finAnterior = $contrato->fecha_fin;

            $contrato->update($attributes);
            $contrato->refresh();

            $cambioInicio = $inicioAnterior && $contrato->fecha_inicio && ! $inicioAnterior->equalTo($contrato->fecha_inicio);

            [$fechaAnterior, $fechaNueva] = $cambioInicio
                ? [$inicioAnterior, $contrato->fecha_inicio]
                : [$finAnterior, $contrato->fecha_fin];

            $diasDesplazamiento = $fechaAnterior && $fechaNueva
                ? (int) $fechaAnterior->diffInDays($fechaNueva, false)
                : 0;

            if ($diasDesplazamiento !== 0) {
                $contrato->prorrogas()->where('tipo', 'prorroga')->orderBy('id')->lockForUpdate()->get()->each(
                    function (ContratoProrroga $prorroga) use ($diasDesplazamiento): void {
                        $fechas = collect(self::CAMPOS_FECHA_PRORROGA)
                            ->filter(fn (string $campo) => $prorroga->{$campo})
                            ->mapWithKeys(fn (string $campo) => [
                                $campo => $prorroga->{$campo}->copy()->addDays($diasDesplazamiento)->toDateString(),
                            ])
                            ->all();

                        $fechas && $prorroga->update($fechas);
                    },
                );
            }

            // Solo el contrato actual se refleja en el colaborador (no los del historial).
            if ($this->contratoActual($colaborador)?->is($contrato)) {
                $this->sincronizarColaborador($colaborador, $contrato);
            }
        });
    }

    /**
     * Elimina un contrato (y sus prórrogas). El colaborador queda con el
     * contrato que resulte actual en el historial, o en null si no queda ninguno.
     */
    public function eliminarContrato(Colaborador $colaborador, ColaboradorContrato $contrato): void
    {
        DB::transaction(function () use ($colaborador, $contrato): void {
            $colaborador = $this->bloquearColaborador($colaborador);
            $contrato = $this->bloquearContrato($colaborador, $contrato);
            $contrato->forceDelete();

            $this->sincronizarColaborador($colaborador);
        });
    }

    /* -----------------------------------------------------------------
     |  Prórrogas
     | ----------------------------------------------------------------- */

    /**
     * Registra una prórroga o finalización en el contrato indicado o en el actual.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function agregarProrroga(
        Colaborador $colaborador,
        array $attributes,
        ?ColaboradorContrato $contratoDestino = null,
    ): ContratoProrroga
    {
        return DB::transaction(function () use ($colaborador, $attributes, $contratoDestino): ContratoProrroga {
            $colaborador = $this->bloquearColaborador($colaborador);
            $contrato = $contratoDestino ?? $this->contratoActual($colaborador);
            if (! $contrato) {
                throw ValidationException::withMessages([
                    'contrato_id' => 'Debe existir un contrato registrado para asociar esta prórroga.',
                ]);
            }
            $contrato = $this->bloquearContrato($colaborador, $contrato);

            $prorroga = $colaborador->prorrogas()->create([
                ...$attributes,
                'contrato_id' => $contrato->id,
                'fecha_anterior' => $attributes['fecha_anterior'] ?? $this->fechaRetiro($contrato),
            ]);

            if ($prorroga->tipo === 'prorroga'
                && $prorroga->fecha_anterior
                && $prorroga->fecha_nueva->lessThanOrEqualTo($prorroga->fecha_anterior)) {
                throw ValidationException::withMessages([
                    'fecha_retiro_empresa' => 'La prórroga debe ampliar la fecha vigente del contrato.',
                ]);
            }
            if ($prorroga->tipo === 'prorroga'
                && $prorroga->fecha_inicio
                && $prorroga->fecha_nueva->lessThan($prorroga->fecha_inicio)) {
                throw ValidationException::withMessages([
                    'fecha_retiro_empresa' => 'La fecha nueva no puede ser anterior al inicio de la prórroga.',
                ]);
            }

            if ($prorroga->tipo === 'prorroga' && $this->contratoActual($colaborador)?->is($contrato)) {
                $this->sincronizarColaborador($colaborador, $contrato);
            }

            return $prorroga;
        });
    }

    /**
     * Crea un contrato histórico sin alterar el contrato actual del colaborador.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function crearContratoHistorico(Colaborador $colaborador, array $attributes): ColaboradorContrato
    {
        return DB::transaction(function () use ($colaborador, $attributes): ColaboradorContrato {
            $colaborador = $this->bloquearColaborador($colaborador);
            $this->validarRangoContrato($attributes);

            return $colaborador->contratos()->create([...$attributes, 'estado' => 'finalizado']);
        });
    }

    /**
     * Crea el contrato inicial solo si otro proceso no lo registró primero.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function crearContratoInicialSiFalta(
        Colaborador $colaborador,
        array $attributes,
    ): ?ColaboradorContrato {
        return DB::transaction(function () use ($colaborador, $attributes): ?ColaboradorContrato {
            $colaborador = $this->bloquearColaborador($colaborador);

            if ($colaborador->contratos()->exists()) {
                return null;
            }

            return $this->crearContratoActual($colaborador, $attributes);
        });
    }

    /**
     * Actualiza una prórroga y recalcula la vigencia del contrato actual.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function actualizarProrroga(
        Colaborador $colaborador,
        ContratoProrroga $prorroga,
        array $attributes,
    ): void {
        DB::transaction(function () use ($colaborador, $prorroga, $attributes): void {
            $colaborador = $this->bloquearColaborador($colaborador);
            $prorroga = $colaborador->prorrogas()->lockForUpdate()->findOrFail($prorroga->getKey());
            $contrato = $this->bloquearContrato($colaborador, $prorroga->contrato);
            $fechaAnterior = $attributes['fecha_anterior'] ?? $prorroga->fecha_anterior;
            $fechaNueva = $attributes['fecha_nueva'] ?? $prorroga->fecha_nueva;
            $fechaInicio = $attributes['fecha_inicio'] ?? $prorroga->fecha_inicio;
            if ($fechaAnterior && $fechaNueva && Carbon::parse($fechaNueva)->lessThanOrEqualTo(Carbon::parse($fechaAnterior))) {
                throw ValidationException::withMessages([
                    'fecha_nueva' => 'La prórroga debe ampliar la fecha vigente del contrato.',
                ]);
            }
            if ($fechaInicio && $fechaNueva && Carbon::parse($fechaNueva)->lessThan(Carbon::parse($fechaInicio))) {
                throw ValidationException::withMessages([
                    'fecha_nueva' => 'La fecha nueva no puede ser anterior al inicio de la prórroga.',
                ]);
            }
            $prorroga->update($attributes);

            if ($this->contratoActual($colaborador)?->is($contrato)) {
                $this->sincronizarColaborador($colaborador, $contrato);
            }
        });
    }

    public function eliminarProrroga(Colaborador $colaborador, ContratoProrroga $prorroga): void
    {
        DB::transaction(function () use ($colaborador, $prorroga): void {
            $colaborador = $this->bloquearColaborador($colaborador);
            $prorroga = $colaborador->prorrogas()->lockForUpdate()->findOrFail($prorroga->getKey());
            $contrato = $this->bloquearContrato($colaborador, $prorroga->contrato);
            $prorroga->delete();

            if ($this->contratoActual($colaborador)?->is($contrato)) {
                $this->sincronizarColaborador($colaborador, $contrato);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function guardarContratoActual(Colaborador $colaborador, array $attributes): ?ColaboradorContrato
    {
        return DB::transaction(function () use ($colaborador, $attributes): ?ColaboradorContrato {
            $colaborador = $this->bloquearColaborador($colaborador);
            $contrato = $this->contratoActual($colaborador);

            if (! $contrato) {
                $attributes = array_replace([
                    'tipo_contrato' => $colaborador->tipo_contrato,
                    'tipo_contrato_otro' => $colaborador->tipo_contrato_otro,
                    'cargo' => $colaborador->cargo,
                    'area' => $colaborador->area,
                    'fecha_inicio' => $colaborador->fecha_ingreso_empresa,
                    'fecha_fin' => $colaborador->fecha_retiro_empresa,
                ], $attributes);

                if (empty($attributes['fecha_inicio'])) {
                    throw ValidationException::withMessages([
                        'fecha_ingreso_empresa' => 'La fecha de inicio es obligatoria para registrar un contrato.',
                    ]);
                }

                return $this->crearContratoActual($colaborador, $attributes);
            }

            $this->actualizarContrato($colaborador, $contrato, $attributes);

            return $contrato->fresh();
        });
    }

    /**
     * @param  Collection<int, ContratoProrroga>  $prorrogas
     * @return Collection<int, int>
     */
    public function numerarProrrogas(Collection $prorrogas): Collection
    {
        $contador = [];

        return $prorrogas
            ->sortBy([['fecha_anterior', 'asc'], ['id', 'asc']])
            ->mapWithKeys(function (ContratoProrroga $prorroga) use (&$contador): array {
                $grupo = $prorroga->contrato_id ?? 'sin-contrato';

                return [$prorroga->id => $contador[$grupo] = ($contador[$grupo] ?? 0) + 1];
            });
    }

    public function numeroProrroga(ContratoProrroga $prorroga): ?int
    {
        return ContratoProrroga::query()
            ->where('tipo', 'prorroga')
            ->where('colaborador_id', $prorroga->colaborador_id)
            ->when(
                $prorroga->contrato_id,
                fn (Builder $query) => $query->where('contrato_id', $prorroga->contrato_id),
                fn (Builder $query) => $query->whereNull('contrato_id'),
            )
            ->where(fn (Builder $query) => $query
                ->where('fecha_anterior', '<', $prorroga->fecha_anterior)
                ->orWhere(fn (Builder $query) => $query
                    ->where('fecha_anterior', $prorroga->fecha_anterior)
                    ->where('id', '<=', $prorroga->id)))
            ->count();
    }

    /* -----------------------------------------------------------------
     |  Sincronización con el colaborador
     | ----------------------------------------------------------------- */

    /**
     * Copia al colaborador los datos de su contrato actual (o del indicado).
     * Sin contrato → todo en null.
     */
    public function sincronizarColaborador(Colaborador $colaborador, ?ColaboradorContrato $contrato = null): void
    {
        $contrato ??= $this->contratoActual($colaborador);

        $colaborador->update([
            'tipo_contrato' => $contrato?->tipo_contrato,
            'tipo_contrato_otro' => $contrato?->tipo_contrato_otro,
            'fecha_ingreso_empresa' => $contrato?->fecha_inicio,
            'fecha_retiro_empresa' => $this->fechaRetiro($contrato),
        ]);
    }

    /**
     * Fecha de retiro = fecha_nueva de la última prórroga, o la fecha fin del contrato.
     */
    private function fechaRetiro(?ColaboradorContrato $contrato): CarbonInterface|string|null
    {
        if (! $contrato) {
            return null;
        }

        return $contrato->prorrogas()
            ->where('tipo', 'prorroga')
            ->orderByDesc('fecha_nueva')
            ->orderByDesc('id')
            ->value('fecha_nueva') ?? $contrato->fecha_fin;
    }

    private function fechaFinalizacionReal(ColaboradorContrato $contrato): CarbonInterface|string|null
    {
        return $contrato->fecha_finalizacion
            ?? $contrato->prorrogas()
                ->where('tipo', 'finalizacion')
                ->orderByDesc('id')
                ->value('fecha_nueva');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function validarRangoContrato(array $attributes, ?ColaboradorContrato $contrato = null): void
    {
        $fechaInicio = $attributes['fecha_inicio'] ?? $contrato?->fecha_inicio;
        $fechaFin = array_key_exists('fecha_fin', $attributes)
            ? $attributes['fecha_fin']
            : $contrato?->fecha_fin;

        if (! $fechaInicio) {
            throw ValidationException::withMessages([
                'fecha_inicio' => 'La fecha de inicio del contrato es obligatoria.',
            ]);
        }

        if ($fechaFin && Carbon::parse($fechaFin)->lessThan(Carbon::parse($fechaInicio))) {
            throw ValidationException::withMessages([
                'fecha_fin' => 'La fecha fin no puede ser anterior a la fecha de inicio.',
            ]);
        }
    }

    private function bloquearColaborador(Colaborador $colaborador): Colaborador
    {
        return Colaborador::query()->lockForUpdate()->findOrFail($colaborador->getKey());
    }

    private function bloquearContrato(Colaborador $colaborador, ?ColaboradorContrato $contrato): ColaboradorContrato
    {
        if (! $contrato) {
            throw ValidationException::withMessages([
                'contrato_id' => 'El contrato seleccionado no pertenece al colaborador.',
            ]);
        }

        return $colaborador->contratos()->reorder()->lockForUpdate()->findOrFail($contrato->getKey());
    }
}