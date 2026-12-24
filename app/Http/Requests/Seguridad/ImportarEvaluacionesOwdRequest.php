<?php

namespace App\Http\Requests\Seguridad;

use Illuminate\Foundation\Http\FormRequest;

class ImportarEvaluacionesOwdRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'archivos' => ['required', 'array', 'min:1'],
            'archivos.*' => ['file', 'mimes:xlsx,xls', 'max:10240'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'mes.required' => 'Seleccione el mes de las evaluaciones OWD.',
            'mes.integer' => 'El mes seleccionado no es válido.',
            'mes.min' => 'El mes seleccionado no es válido.',
            'mes.max' => 'El mes seleccionado no es válido.',
            'anio.required' => 'Indique el año de las evaluaciones OWD.',
            'anio.integer' => 'El año debe ser un número válido.',
            'anio.min' => 'El año debe estar entre 2000 y 2100.',
            'anio.max' => 'El año debe estar entre 2000 y 2100.',
        ];
    }
}
