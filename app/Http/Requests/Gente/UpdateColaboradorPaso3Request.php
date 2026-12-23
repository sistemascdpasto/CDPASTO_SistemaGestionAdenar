<?php

namespace App\Http\Requests\Gente;

use App\Http\Requests\Gente\Concerns\ValidatesCargoArea;
use App\Http\Requests\Gente\Concerns\ValidatesCargoHistorial;
use App\Http\Requests\Gente\Concerns\ValidatesColaboradorDocumentos;
use App\Http\Requests\Seguridad\Concerns\ValidatesFutureDates;
use App\Models\Gente\OpcionCatalogo;
use App\Models\Seguridad\Colaborador;
use App\Services\Gente\ContratoVigenciaService;
use App\Support\Gente\ColaboradorPaso3Policy;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator as ValidatorFacade;

class UpdateColaboradorPaso3Request extends FormRequest
{
    use ValidatesCargoArea;
    use ValidatesCargoHistorial;
    use ValidatesColaboradorDocumentos;
    use ValidatesFutureDates;

    public function authorize(): bool
    {
        return true;
    }

    /* -----------------------------------------------------------------
     |  Preparación de datos
     | -----------------------------------------------------------------
     */

    protected function prepareForValidation(): void
    {
        $this->normalizarCamposDeArea();
        $this->normalizarAreasDeCargosEditados();
    }

    private function normalizarCamposDeArea(): void
    {
        foreach (['area', 'nuevo_area'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => OpcionCatalogo::normalizarArea($this->input($campo))]);
            }
        }
    }

    private function normalizarAreasDeCargosEditados(): void
    {
        if (! is_string($this->input('cargos_editados'))) {
            return;
        }

        $cargos = json_decode($this->input('cargos_editados'), true);

        if (! is_array($cargos)) {
            return;
        }

        $this->merge([
            'cargos_editados' => json_encode(array_map($this->normalizarAreaDeCargo(...), $cargos)),
        ]);
    }

    private function normalizarAreaDeCargo(mixed $cargo): mixed
    {
        if (is_array($cargo) && is_string($cargo['area'] ?? null)) {
            $cargo['area'] = OpcionCatalogo::normalizarArea($cargo['area']);
        }

        return $cargo;
    }

    /* -----------------------------------------------------------------
     |  Reglas
     | -----------------------------------------------------------------
     */

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->reglasCargo(),
            ...$this->reglasSena(),
            ...$this->reglasVinculacion(),
            ...$this->reglasNuevoContrato(),
            ...$this->reglasEdicionYEstado(),
            ...$this->reglasVacaciones(),
            ...$this->documentoRules(ColaboradorDocumentoCampos::paso3()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasCargo(): array
    {
        $requeridoSiHayCargoInicial = Rule::requiredIf(fn () => $this->necesitaCargoInicial());

        return [
            'area' => ['nullable', $this->reglaAreaValida()],
            'area_otro' => ['nullable', 'string', 'max:100'],
            'cargo' => ['nullable', $requeridoSiHayCargoInicial, 'string', 'max:100'],
            'perfil_nombre' => ['nullable', 'string', 'max:150'],
            'perfil' => ['nullable', 'string'],
            'registrar_cargo_inicial' => ['nullable', 'boolean'],
            'forzar_nuevo_cargo' => ['nullable', 'boolean'],
            'cargo_fecha_inicio' => ['nullable', $requeridoSiHayCargoInicial, 'date'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasSena(): array
    {
        return [
            'sena_especialidad' => ['nullable', 'string', 'max:150'],
            'sena_numero_grupo' => ['nullable', 'integer'],
            'sena_institucion' => ['nullable', 'string', 'max:150'],
            'sena_nit' => ['nullable', 'string', 'max:30'],
            'sena_centro_formacion' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasVinculacion(): array
    {
        return [
            'centro' => ['nullable', 'string', 'max:100'],
            'perfil_configuracion' => [
                'nullable',
                'string',
                'max:100',
                Rule::in(OpcionCatalogo::opcionesDe('perfil_colaborador')),
            ],
            'centro_otro' => ['nullable', 'string', 'max:100'],
            'centro_trabajo' => ['nullable', 'string', 'max:100'],
            'centro_trabajo_otro' => ['nullable', 'string', 'max:100'],
            'fecha_ingreso_empresa' => ['nullable', 'date'],
            'fecha_retiro_empresa' => ['nullable', 'date'],
            'fecha_finalizacion' => [
                'nullable',
                Rule::requiredIf(fn () => $this->finalizaContrato()),
                'date',
            ],
            'motivo_retiro' => ['nullable', Rule::in(config('gente.colaboradores.motivos_retiro'))],
            'motivo_retiro_observaciones' => ['nullable', 'string', 'max:2000'],
            'tipo_contrato' => ['nullable', 'string', 'max:100'],
            'tipo_contrato_otro' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasNuevoContrato(): array
    {
        $requeridoSiHayContratoYCargo = Rule::requiredIf(fn () => $this->requiereContratoYCargo());

        return [
            'es_nuevo_contrato' => [
                'nullable',
                'boolean',
                Rule::requiredIf(fn () => $this->reactivaColaborador()),
            ],
            'nuevo_tipo_contrato' => ['nullable', $requeridoSiHayContratoYCargo, 'string', 'max:100'],
            'nuevo_tipo_contrato_otro' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('nuevo_tipo_contrato') === 'Otro'),
                'string',
                'max:100',
            ],
            'nuevo_cargo' => ['nullable', $requeridoSiHayContratoYCargo, 'string', 'max:100'],
            'nuevo_area' => ['nullable', $this->reglaAreaValida()],
            'nuevo_area_otro' => ['nullable', 'string', 'max:100'],
            'nuevo_fecha_inicio' => [
                'nullable',
                Rule::requiredIf(fn () => $this->boolean('es_nuevo_contrato') || $this->requiereContratoYCargo()),
                'date',
            ],
            'nuevo_fecha_fin' => ['nullable', 'date', 'after_or_equal:nuevo_fecha_inicio'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasEdicionYEstado(): array
    {
        return [
            'contratos_editados' => ['nullable', 'json'],
            'cargos_editados' => ['nullable', 'json'],
            'is_active' => ['nullable', 'boolean'],
            'codigo_qr_skap' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasVacaciones(): array
    {
        return [
            'vacaciones_aplica' => ['nullable', Rule::in(['no_aplica', 'aplica'])],
            ...$this->reglasRangoVacaciones('vacaciones'),
            ...$this->reglasRangoVacaciones('vacaciones_pagadas'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasRangoVacaciones(string $prefijo): array
    {
        $colaborador = $this->route('colaborador');
        $desde = "{$prefijo}_fecha_desde";
        $hasta = "{$prefijo}_fecha_hasta";

        return [
            $desde => ['nullable', 'date', $this->futureUnlessUnchanged($colaborador, $desde)],
            $hasta => ['nullable', 'date', "after_or_equal:{$desde}", $this->futureUnlessUnchanged($colaborador, $hasta)],
        ];
    }

    private function reglaAreaValida(): mixed
    {
        return Rule::in(OpcionCatalogo::opcionesDe('area'));
    }

    /* -----------------------------------------------------------------
     |  Validaciones posteriores
     | -----------------------------------------------------------------
     */

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->logArchivosDocumentoRechazados($v, ColaboradorDocumentoCampos::paso3()));
        $validator->after(fn (Validator $v) => $this->validarTipoContratoParaFechas($v));
        $validator->after(fn (Validator $v) => $this->validarFechaCargoObligatoria($v));
        $validator->after(fn (Validator $v) => $this->validarFechaInicioCargo($v, $this->necesitaCargoInicial()));
        $validator->after(fn (Validator $v) => $this->validarRelacionesCargoArea($v));
        $validator->after(fn (Validator $v) => $this->validarFechasContrato($v));
        $validator->after(fn (Validator $v) => $this->validarFechasCargosEditados($v));
    }

    private function validarTipoContratoParaFechas(Validator $validator): void
    {
        $colaborador = $this->colaborador();

        if (! $colaborador || $colaborador->contratos()->exists() || $this->boolean('es_nuevo_contrato')) {
            return;
        }

        $enviaFechas = $this->filled('fecha_ingreso_empresa') || $this->filled('fecha_retiro_empresa');

        $this->errorSi(
            $validator,
            $enviaFechas && blank($this->input('tipo_contrato', $colaborador->tipo_contrato)),
            'tipo_contrato',
            'Selecciona el tipo de contrato para guardar las fechas.',
        );
    }

    private function validarFechaCargoObligatoria(Validator $validator): void
    {
        $this->errorSi(
            $validator,
            $this->necesitaCargoInicial() && empty($this->input('cargo_fecha_inicio')),
            'cargo_fecha_inicio',
            'No puedes dejar este campo sin fecha. La fecha de inicio del cargo es obligatoria.',
        );
    }

    /* -----------------------------------------------------------------
     |  Cargo y área
     | -----------------------------------------------------------------
     */

    private function validarRelacionesCargoArea(Validator $validator): void
    {
        $colaborador = $this->colaborador();

        if (! $colaborador || $this->finalizaContrato()) {
            return;
        }

        $this->validarCargoAreaPrincipal($validator, $colaborador);
        $this->validarCargoAreaEditados($validator, $colaborador);
    }

    private function validarCargoAreaPrincipal(Validator $validator, Colaborador $colaborador): void
    {
        $creaContrato = ColaboradorPaso3Policy::debeCrearContrato(
            $colaborador,
            $this->boolean('es_nuevo_contrato'),
            $this->cambiaEstado(),
            $this->estadoSolicitado($colaborador),
        );

        $this->validarCargoAreaAsignacion(
            $validator,
            $creaContrato ? ($this->input('nuevo_cargo') ?: $this->input('cargo')) : $this->input('cargo'),
            $creaContrato ? ($this->input('nuevo_area') ?: $this->input('area')) : $this->input('area'),
            $colaborador->cargo,
            $colaborador->area,
            'cargo',
            $creaContrato || $this->boolean('registrar_cargo_inicial'),
        );
    }

    private function validarCargoAreaEditados(Validator $validator, Colaborador $colaborador): void
    {
        foreach ($this->listaJson('cargos_editados') as $datos) {
            if (! is_array($datos)) {
                continue;
            }

            $cargo = $colaborador->cargos()->find($datos['id'] ?? null);

            if (! $cargo) {
                continue;
            }

            $this->validarCargoAreaAsignacion(
                $validator,
                $datos['cargo'] ?? $cargo->cargo,
                $datos['area'] ?? $cargo->area,
                $cargo->cargo,
                $cargo->area,
                'cargos_editados',
            );
        }
    }

    private function validarFechasCargosEditados(Validator $validator): void
    {
        $colaborador = $this->colaborador();
        if (! $colaborador) {
            return;
        }

        $contratoVigencia = app(ContratoVigenciaService::class);

        foreach ($this->listaJson('cargos_editados') as $datos) {
            if (! is_array($datos) || empty($datos['id'])) {
                continue;
            }

            $cargo = $colaborador->cargos()->find($datos['id']);
            if (! $cargo) {
                continue;
            }

            $fechas = [
                'fecha_inicio' => $datos['fecha_inicio'] ?? $cargo->fecha_inicio?->toDateString(),
                'fecha_fin' => array_key_exists('fecha_fin', $datos)
                    ? ($datos['fecha_fin'] ?: null)
                    : $cargo->fecha_fin?->toDateString(),
            ];
            $validacionFechas = ValidatorFacade::make($fechas, [
                'fecha_inicio' => ['required', 'date'],
                'fecha_fin' => ['nullable', 'date', 'after_or_equal:fecha_inicio'],
            ]);

            if ($validacionFechas->fails()) {
                foreach ($validacionFechas->errors()->all() as $mensaje) {
                    $validator->errors()->add('cargos_editados', $mensaje);
                }

                continue;
            }

            $fechaInicio = Carbon::parse($fechas['fecha_inicio'])->toDateString();
            $fechaFin = filled($fechas['fecha_fin'])
                ? Carbon::parse($fechas['fecha_fin'])->toDateString()
                : null;

            if (
                $fechaInicio === $cargo->fecha_inicio?->toDateString()
                && $fechaFin === $cargo->fecha_fin?->toDateString()
            ) {
                continue;
            }

            if (! $fechaInicio || ! $contrato = $contratoVigencia->contratoParaFechaCargo($colaborador, $fechaInicio)) {
                $validator->errors()->add(
                    'cargos_editados',
                    'La fecha de inicio del cargo debe estar dentro de la vigencia del contrato o de una prórroga.',
                );

                continue;
            }

            $fechaMaxima = $contratoVigencia->fechaFinMaximaHistorialCargo($contrato);
            if ($fechaFin && $fechaMaxima && Carbon::parse($fechaFin)->greaterThan($fechaMaxima)) {
                $validator->errors()->add(
                    'cargos_editados',
                    'La fecha fin del historial no puede superar la fecha límite aplicable del contrato.',
                );
            }
        }
    }

    /* -----------------------------------------------------------------
     |  Fechas de contrato
     | -----------------------------------------------------------------
     */

    private function validarFechasContrato(Validator $validator): void
    {
        $colaborador = $this->colaborador();

        if (! $colaborador) {
            return;
        }

        $this->validarRangoContratoPrincipal($validator, $colaborador);
        $this->validarRangoContratosEditados($validator);

        if (! $this->cambiaEstado()) {
            return;
        }

        $this->estadoSolicitado($colaborador)
            ? $this->validarReingreso($validator, $colaborador)
            : $this->validarFinalizacion($validator, $colaborador);
    }

    private function validarRangoContratoPrincipal(Validator $validator, Colaborador $colaborador): void
    {
        $this->errorSi(
            $validator,
            $this->rangoInvertido(
                $this->input('fecha_ingreso_empresa', $colaborador->fecha_ingreso_empresa?->toDateString()),
                $this->input('fecha_retiro_empresa'),
            ),
            'fecha_retiro_empresa',
            'La fecha fin no puede ser anterior a la fecha de inicio.',
        );
    }

    private function validarRangoContratosEditados(Validator $validator): void
    {
        foreach ($this->listaJson('contratos_editados') as $contrato) {
            $this->errorSi(
                $validator,
                is_array($contrato)
                    && $this->rangoInvertido($contrato['fecha_inicio'] ?? null, $contrato['fecha_fin'] ?? null),
                'contratos_editados',
                'La fecha fin no puede ser anterior a la fecha de inicio.',
            );
        }
    }

    private function validarFinalizacion(Validator $validator, Colaborador $colaborador): void
    {
        $fechaReal = $this->input('fecha_finalizacion');
        $contrato = $colaborador->contratos()->where('estado', 'activo')->orderByDesc('id')->first();

        $this->errorSi(
            $validator,
            $fechaReal && $fechaReal > today()->toDateString(),
            'fecha_finalizacion',
            'La fecha real de finalización no puede ser futura.',
        );

        $this->errorSi(
            $validator,
            $fechaReal && $contrato?->fecha_inicio && $fechaReal < $contrato->fecha_inicio->toDateString(),
            'fecha_finalizacion',
            'La fecha real de finalización no puede ser anterior al inicio del contrato.',
        );

        $this->errorSi(
            $validator,
            $this->boolean('es_nuevo_contrato'),
            'es_nuevo_contrato',
            'Finalizar un contrato no crea otro contrato.',
        );
    }

    private function validarReingreso(Validator $validator, Colaborador $colaborador): void
    {
        $fechaLimite = app(ContratoVigenciaService::class)->fechaLimiteNuevoContrato($colaborador);
        if (! $fechaLimite) {
            $validator->errors()->add(
                'nuevo_fecha_inicio',
                'El contrato anterior debe tener fecha fin o fecha real de finalización para registrar otro.',
            );

            return;
        }

        $inicioNuevo = $this->date('nuevo_fecha_inicio')?->startOfDay();

        $this->errorSi(
            $validator,
            $inicioNuevo && $inicioNuevo->lessThanOrEqualTo($fechaLimite),
            'nuevo_fecha_inicio',
            'El nuevo contrato debe iniciar después de la fecha límite del contrato anterior.',
        );
    }

    /* -----------------------------------------------------------------
     |  Estado y utilidades
     | -----------------------------------------------------------------
     */

    private function colaborador(): ?Colaborador
    {
        $colaborador = $this->route('colaborador');

        return $colaborador instanceof Colaborador ? $colaborador : null;
    }

    private function cambiaEstado(): bool
    {
        $colaborador = $this->colaborador();

        return $colaborador
            && $this->has('is_active')
            && ColaboradorPaso3Policy::cambiaEstado($colaborador, $this->boolean('is_active'));
    }

    private function estadoSolicitado(Colaborador $colaborador): bool
    {
        return $this->boolean('is_active', (bool) $colaborador->is_active);
    }

    private function finalizaContrato(): bool
    {
        return $this->cambiaEstado() && ! $this->boolean('is_active');
    }

    private function reactivaColaborador(): bool
    {
        return $this->cambiaEstado() && $this->boolean('is_active');
    }

    private function requiereContratoYCargo(): bool
    {
        return $this->boolean('es_nuevo_contrato') || $this->reactivaColaborador();
    }

    private function necesitaCargoInicial(): bool
    {
        return $this->requiereContratoYCargo() || $this->boolean('registrar_cargo_inicial');
    }

    private function rangoInvertido(mixed $inicio, mixed $fin): bool
    {
        return ! empty($inicio) && ! empty($fin) && $fin < $inicio;
    }

    /**
     * @return array<mixed>
     */
    private function listaJson(string $campo): array
    {
        $lista = json_decode((string) $this->input($campo, '[]'), true);

        return is_array($lista) ? $lista : [];
    }

    private function errorSi(Validator $validator, bool $condicion, string $campo, string $mensaje): void
    {
        if ($condicion) {
            $validator->errors()->add($campo, $mensaje);
        }
    }
}
