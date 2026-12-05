<?php

namespace App\Http\Requests\Gente;

use App\Models\Seguridad\Colaborador;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateContratoColaboradorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $colaborador = $this->route('colaborador');

        return $colaborador instanceof Colaborador
            && $this->user()?->can('updateContract', $colaborador) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'fecha_ingreso_empresa' => ['nullable', 'date'],
            'fecha_retiro_empresa' => ['nullable', 'date'],
            'cargo' => ['nullable', 'string', 'max:100'],
            'tipo_contrato' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (
                    $validator->errors()->has('fecha_ingreso_empresa')
                    || $validator->errors()->has('fecha_retiro_empresa')
                ) {
                    return;
                }

                $colaborador = $this->route('colaborador');
                if (! $colaborador instanceof Colaborador) {
                    return;
                }

                $fechaInicio = $this->input('fecha_ingreso_empresa', $colaborador->fecha_ingreso_empresa?->toDateString());
                $fechaFin = $this->input('fecha_retiro_empresa', $colaborador->fecha_retiro_empresa?->toDateString());

                if ($fechaInicio && $fechaFin && $fechaFin < $fechaInicio) {
                    $validator->errors()->add('fecha_retiro_empresa', 'La fecha fin no puede ser anterior a la fecha de inicio.');
                }

                if (
                    ! $colaborador->contratos()->exists()
                    && ($this->filled('fecha_ingreso_empresa') || $this->filled('fecha_retiro_empresa'))
                    && blank($this->input('tipo_contrato', $colaborador->tipo_contrato))
                ) {
                    $validator->errors()->add('tipo_contrato', 'Selecciona el tipo de contrato para guardar las fechas.');
                }
            },
        ];
    }
}
