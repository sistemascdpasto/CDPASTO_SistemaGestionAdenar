<?php

namespace App\Http\Requests\Admin;

use App\Support\ModuleAccessRegistry;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'identification_number' => [
                'required', 'string', 'max:30',
                Rule::unique('users', 'identification_number')->ignore($this->route('user'))->whereNull('deleted_at'),
            ],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($this->route('user'))->whereNull('deleted_at'),
            ],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'is_active' => ['boolean'],
            'modulos_personalizados' => ['boolean'],
            'alertas_contratos_tres_veces_dia' => ['boolean'],
            'submodulos' => ['nullable', 'array'],
            'submodulos.*' => ['array'],
            'submodulos.*.*' => ['string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $user = $this->route('user');
            if (
                $user instanceof User
                && $this->has('is_active')
                && $user->colaborador()->exists()
                && $this->boolean('is_active') !== (bool) $user->is_active
            ) {
                $validator->errors()->add(
                    'is_active',
                    'El estado laboral debe cambiarse desde el flujo de contratos del colaborador.',
                );
            }

            foreach ((array) $this->input('submodulos', []) as $moduleSlug => $keys) {
                foreach ((array) $keys as $key) {
                    if (! ModuleAccessRegistry::exists((string) $moduleSlug, (string) $key)) {
                        $validator->errors()->add('submodulos', "Submódulo inválido: {$moduleSlug}.{$key}.");
                    }
                }
            }
        });
    }
}
