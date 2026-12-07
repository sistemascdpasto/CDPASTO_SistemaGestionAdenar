<?php

namespace App\Http\Requests\Gente;

use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ContratoProrroga;
use App\Models\Seguridad\Colaborador;
use App\Services\Gente\ContratoVigenciaService;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProrrogarContratoRequest extends FormRequest
{
    private const TIPO_PRORROGA = 'prorroga';

    private const TIPO_FINALIZACION = 'finalizacion';

    /* -----------------------------------------------------------------
     |  Autorización
     | -----------------------------------------------------------------
     */

    public function authorize(): bool
    {
        $colaborador = $this->colaborador();

        if (! $colaborador) {
            return false;
        }

        if ($this->filled('contrato_id')) {
            $contrato = $this->contratoSolicitado($colaborador);

            if (! $contrato) {
                return false;
            }
        } else {
            $contrato = $this->contratoActivoMasReciente($colaborador);
        }

        $ability = $this->tipo() === self::TIPO_FINALIZACION
            ? 'finalizeContract'
            : 'updateContract';

        return $this->user()?->can($ability, [$colaborador, $contrato]) === true;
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
            'fecha_inicio_prorroga' => ['nullable', 'date'],
            'fecha_retiro_empresa' => ['required', 'date'],
            'tipo' => ['nullable', Rule::in([self::TIPO_PRORROGA, self::TIPO_FINALIZACION])],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'documento' => ['nullable', 'file', 'mimes:'.ColaboradorDocumentoCampos::MIMES, 'max:10240'],
            'contrato_id' => ['nullable', 'integer', 'exists:colaborador_contratos,id'],
            ...$this->reglasNuevoContrato(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'documento.max' => 'El documento no puede superar los 10 MB.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglasNuevoContrato(): array
    {
        $requeridoSiCrea = Rule::requiredIf(fn () => $this->creaNuevoContrato());

        return [
            'crear_nuevo_contrato' => ['nullable', 'boolean'],
            'nuevo_contrato_tipo' => ['nullable', $requeridoSiCrea, 'string', 'max:255'],
            'nuevo_contrato_inicio' => ['nullable', $requeridoSiCrea, 'date'],
            'nuevo_contrato_fin' => [
                'nullable',
                Rule::requiredIf(fn () => $this->creaNuevoContrato() && $this->tipo() === self::TIPO_PRORROGA),
                'date',
                'after_or_equal:nuevo_contrato_inicio',
            ],
        ];
    }

    /* -----------------------------------------------------------------
     |  Validaciones posteriores
     | -----------------------------------------------------------------
     */

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->validarFechasDelContrato($validator),
        ];
    }

    private function validarFechasDelContrato(Validator $validator): void
    {
        $colaborador = $this->colaborador();

        if (! $colaborador || $validator->errors()->has('fecha_retiro_empresa')) {
            return;
        }

        $vigencia = app(ContratoVigenciaService::class);
        $objetivo = $this->contratoSolicitado($colaborador);
        $actual = $vigencia->contratoActual($colaborador);

        match ($this->tipo()) {
            self::TIPO_FINALIZACION => $this->validarFinalizacion($validator, $objetivo ?? $actual),
            self::TIPO_PRORROGA => $this->validarProrroga($validator, $vigencia, $colaborador, $objetivo, $actual),
            default => null,
        };
    }

    private function validarProrroga(
        Validator $validator,
        ContratoVigenciaService $vigencia,
        Colaborador $colaborador,
        ?ColaboradorContrato $objetivo,
        ?ColaboradorContrato $actual,
    ): void {
        if ($this->nuevoContratoTieneErrores($validator)) {
            return;
        }

        $contrato = $objetivo ?? $actual;
        if (
            ! $this->creaNuevoContrato()
            && (! $contrato?->fecha_inicio || ! $contrato?->fecha_fin)
        ) {
            $validator->errors()->add(
                'contrato_id',
                'Para registrar una prórroga, el contrato debe tener fecha de inicio y fecha de fin.',
            );

            return;
        }

        $esAnual = $this->esProrrogaAnual($vigencia, $colaborador, $contrato);
        $vigenciaAnterior = $this->creaNuevoContrato()
            ? $this->input('nuevo_contrato_fin')
            : $this->finDeVigencia($contrato);
        $fechaFin = $this->fechaFin();

        $this->validarAmpliacionDeVigencia($validator, $fechaFin, $vigenciaAnterior);

        if (! $this->filled('fecha_inicio_prorroga')) {
            $this->exigirFechaInicioSiEsAnual($validator, $esAnual);

            return;
        }

        if ($validator->errors()->has('fecha_inicio_prorroga')) {
            return;
        }

        $fechaInicio = $this->date('fecha_inicio_prorroga')?->startOfDay();

        if (! $fechaInicio || ! $fechaFin) {
            return;
        }

        [$limite, $mensaje] = match (true) {
            $this->creaNuevoContrato() => [
                $vigenciaAnterior,
                'La fecha de inicio debe ser posterior al vencimiento del contrato nuevo.',
            ],
            ! $objetivo || $objetivo->id === $actual?->id => [
                $colaborador->fecha_retiro_empresa,
                'La fecha de inicio debe ser posterior al vencimiento del contrato actual.',
            ],
            default => [
                $vigenciaAnterior,
                'La fecha de inicio debe ser posterior a la fecha final del contrato seleccionado (:fecha).',
            ],
        };

        $this->validarInicioPosteriorA($validator, $fechaInicio, $limite, $mensaje);
        $this->validarRangoDeProrroga($validator, $fechaInicio, $fechaFin, $esAnual);
    }

    private function exigirFechaInicioSiEsAnual(Validator $validator, bool $esAnual): void
    {
        $this->errorSi(
            $validator,
            $esAnual,
            'fecha_inicio_prorroga',
            'La prórroga anual requiere una fecha de inicio.',
        );
    }

    private function validarFinalizacion(Validator $validator, ?ColaboradorContrato $contrato): void
    {
        // Sin contrato registrado no puede finalizarse formalmente.
        if (! $contrato) {
            $validator->errors()->add(
                'fecha_retiro_empresa',
                'No hay un contrato registrado que pueda finalizarse. Registre primero los datos del contrato.',
            );

            return;
        }

        $fechaFin = $this->fechaFin();
        $inicio = $contrato?->fecha_inicio;

        $this->errorSi(
            $validator,
            $fechaFin && $fechaFin->greaterThan(Carbon::today()),
            'fecha_retiro_empresa',
            'La fecha real de finalización no puede ser futura.',
        );

        $this->errorSi(
            $validator,
            $fechaFin && $inicio && $fechaFin->lessThan($this->inicioDelDia($inicio)),
            'fecha_retiro_empresa',
            'La fecha real de finalización no puede ser anterior al inicio del contrato.',
        );
    }

    private function validarAmpliacionDeVigencia(
        Validator $validator,
        ?CarbonInterface $fechaFin,
        mixed $vigenciaAnterior,
    ): void {
        $this->errorSi(
            $validator,
            $fechaFin && $vigenciaAnterior
                && $fechaFin->lessThanOrEqualTo($this->inicioDelDia($vigenciaAnterior)),
            'fecha_retiro_empresa',
            'La fecha nueva debe ampliar la vigencia actual del contrato.',
        );
    }

    private function validarInicioPosteriorA(
        Validator $validator,
        CarbonInterface $fechaInicio,
        mixed $fechaLimite,
        string $mensaje,
    ): void {
        $limite = $fechaLimite ? $this->inicioDelDia($fechaLimite) : null;

        $this->errorSi(
            $validator,
            $limite && $fechaInicio->lessThanOrEqualTo($limite),
            'fecha_inicio_prorroga',
            str_replace(':fecha', $limite?->format('d/m/Y') ?? '', $mensaje),
        );
    }

    private function validarRangoDeProrroga(
        Validator $validator,
        CarbonInterface $fechaInicio,
        CarbonInterface $fechaFin,
        bool $esProrrogaAnual,
    ): void {
        $this->errorSi(
            $validator,
            $fechaFin->lessThan($fechaInicio),
            'fecha_retiro_empresa',
            'La fecha de finalización debe ser igual o posterior al inicio de la prórroga.',
        );

        $this->errorSi(
            $validator,
            $esProrrogaAnual && ! $fechaFin->equalTo(ContratoProrroga::fechaFinAnual($fechaInicio)),
            'fecha_retiro_empresa',
            'Después de las primeras tres prórrogas, la vigencia debe ser anual y finalizar el día anterior al aniversario de inicio.',
        );
    }

    private function errorSi(Validator $validator, bool $condicion, string $campo, string $mensaje): void
    {
        if ($condicion) {
            $validator->errors()->add($campo, $mensaje);
        }
    }

    /* -----------------------------------------------------------------
     |  Consultas y utilidades
     | -----------------------------------------------------------------
     */

    private function colaborador(): ?Colaborador
    {
        $colaborador = $this->route('colaborador');

        return $colaborador instanceof Colaborador ? $colaborador : null;
    }

    private function contratoSolicitado(Colaborador $colaborador): ?ColaboradorContrato
    {
        if (! $this->filled('contrato_id')) {
            return null;
        }

        $contrato = $colaborador->contratos()->find($this->input('contrato_id'));

        return $contrato instanceof ColaboradorContrato ? $contrato : null;
    }

    private function contratoActivoMasReciente(Colaborador $colaborador): ?ColaboradorContrato
    {
        return $colaborador->contratos()
            ->where('estado', 'activo')
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Fecha de la última prórroga o, si no hay, la fecha final del contrato.
     */
    private function finDeVigencia(?ColaboradorContrato $contrato): mixed
    {
        return $contrato?->prorrogas()
            ->where('tipo', self::TIPO_PRORROGA)
            ->orderByDesc('fecha_nueva')
            ->orderByDesc('id')
            ->value('fecha_nueva') ?? $contrato?->fecha_fin;
    }

    private function esProrrogaAnual(
        ContratoVigenciaService $vigencia,
        Colaborador $colaborador,
        ?ColaboradorContrato $contrato,
    ): bool {
        $numeroProrroga = $vigencia->cantidadProrrogas($colaborador, $contrato) + 1;

        return ! $vigencia->esAprendiz($colaborador, $contrato)
            && ContratoProrroga::esProrrogaAnual($numeroProrroga);
    }

    private function nuevoContratoTieneErrores(Validator $validator): bool
    {
        return $this->creaNuevoContrato()
            && $validator->errors()->hasAny([
                'nuevo_contrato_inicio',
                'nuevo_contrato_fin',
                'nuevo_contrato_tipo',
            ]);
    }

    private function tipo(): mixed
    {
        return $this->input('tipo', self::TIPO_PRORROGA);
    }

    private function creaNuevoContrato(): bool
    {
        return $this->boolean('crear_nuevo_contrato');
    }

    private function fechaFin(): ?CarbonInterface
    {
        return $this->date('fecha_retiro_empresa')?->startOfDay();
    }

    private function inicioDelDia(mixed $fecha): CarbonInterface
    {
        return Carbon::parse($fecha)->startOfDay();
    }
}
