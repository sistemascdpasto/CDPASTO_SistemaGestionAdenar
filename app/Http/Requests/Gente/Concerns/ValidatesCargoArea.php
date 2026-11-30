<?php

namespace App\Http\Requests\Gente\Concerns;

use App\Models\Gente\Cargo;
use Illuminate\Contracts\Validation\Validator;

trait ValidatesCargoArea
{
    protected function validarCargoAreaAsignacion(
        Validator $validator,
        mixed $cargo,
        mixed $area,
        ?string $cargoActual,
        ?string $areaActual,
        string $errorKey,
        bool $forzarValidacion = false,
    ): void {
        $nombreCargo = mb_strtoupper(trim((string) $cargo), 'UTF-8');
        $areaSeleccionada = trim((string) $area);
        $nombreCargoActual = mb_strtoupper(trim((string) $cargoActual), 'UTF-8');
        $areaActual = trim((string) $areaActual);

        if (! $forzarValidacion && $nombreCargo === $nombreCargoActual && $areaSeleccionada === $areaActual) {
            return;
        }

        if ($nombreCargo === '' && $areaSeleccionada === '') {
            return;
        }

        if ($nombreCargo === '' || $areaSeleccionada === '') {
            $validator->errors()->add($errorKey, 'Seleccione un cargo y su área asociada.');

            return;
        }

        $areaCatalogo = Cargo::query()
            ->where('nombre', $nombreCargo)
            ->value('area');

        if ($areaCatalogo !== $areaSeleccionada) {
            $validator->errors()->add(
                $errorKey,
                'El cargo no está asociado al área seleccionada. Verifique la relación en Configuración de catálogos.',
            );
        }
    }
}
