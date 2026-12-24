<?php

namespace App\Http\Requests\Seguridad;

use Illuminate\Foundation\Http\FormRequest;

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
            'periodo' => ['required', 'date_format:Y-m'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
