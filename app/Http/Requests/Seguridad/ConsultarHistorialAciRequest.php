<?php

namespace App\Http\Requests\Seguridad;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ConsultarHistorialAciRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'periodo' => ['sometimes', 'nullable', 'date_format:Y-m'],
            'fecha_desde' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'folio' => ['sometimes', 'nullable', 'string'],
            'area' => ['sometimes', 'nullable', 'string'],
            'tipo_riesgo' => ['sometimes', 'nullable', 'string'],
            'centro' => ['sometimes', 'nullable', 'string'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fechaDesde = $this->input('fecha_desde');
            $fechaHasta = $this->input('fecha_hasta');

            if ($fechaDesde && $fechaHasta && $fechaHasta < $fechaDesde) {
                $validator->errors()->add('fecha_hasta', 'La fecha final debe ser igual o posterior a la fecha inicial.');
            }
        });
    }
}
