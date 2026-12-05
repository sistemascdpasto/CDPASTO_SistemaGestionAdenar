<?php

namespace App\Http\Requests\Gente\Concerns;

use App\Models\Seguridad\Colaborador;
use App\Support\Gente\ColaboradorPaso3Policy;
use Illuminate\Contracts\Validation\Validator;

/**
 * Lógica única de validación del cambio de cargo, compartida por todos los
 * Form Requests que pueden recibir `cargo` + `cargo_fecha_inicio` (el wizard
 * del paso 3 y la edición completa del colaborador).
 *
 * Reglas:
 *  - Sin fecha (Escenario A): no hay nada que validar del historial; el
 *    controlador solo edita el cargo.
 *  - Fecha puesta pero el cargo es el mismo (Escenario B): no bloquea; el
 *    controlador informa al usuario y avanza sin error.
 *  - Cargo cambiado + fecha (Escenario C): la fecha no puede ser anterior a la
 *    fecha de inicio del cargo actual y debe pertenecer al periodo del
 *    contrato o a una prórroga registrada (regla central del modelo).
 */
trait ValidatesCargoHistorial
{
    protected function validarFechaInicioCargo(Validator $validator, bool $validarMismoCargo = false): void
    {
        $colaborador = $this->route('colaborador');
        $cargo = $this->input('cargo');
        $cargoFechaInicio = $this->input('cargo_fecha_inicio');

        // Sin fecha = "solo está editando" (Escenario A).
        if (! $colaborador || ! $cargo || empty($cargoFechaInicio)) {
            return;
        }

        $cargoActualNombre = $colaborador->cargoActual?->cargo ?? $colaborador->cargo;

        // Mismo cargo + fecha (Escenario B): no bloquea.
        if ($cargo === $cargoActualNombre && ! $validarMismoCargo) {
            return;
        }

        // Cargo cambiado + fecha (Escenario C): coherencia con el historial.
        $cargoActivo = $colaborador->cargoActual;

        if ($cargoActivo && $cargoFechaInicio < $cargoActivo->fecha_inicio->toDateString()) {
            $validator->errors()->add(
                'cargo_fecha_inicio',
                'La fecha de inicio del nuevo cargo no puede ser anterior a la fecha de inicio del cargo actual.'
            );
        }

        $nuevoContratoDesde = $this->input('nuevo_fecha_inicio');
        $nuevoContratoHasta = $this->input('nuevo_fecha_fin');
        $estadoSolicitado = $this->has('is_active')
            ? $this->boolean('is_active')
            : (bool) $colaborador->is_active;
        $creaContrato = $colaborador instanceof Colaborador && ColaboradorPaso3Policy::debeCrearContrato(
            $colaborador,
            $this->boolean('es_nuevo_contrato'),
            ColaboradorPaso3Policy::cambiaEstado($colaborador, $estadoSolicitado),
        );

        if ($creaContrato && $nuevoContratoDesde) {
            if (
                $cargoFechaInicio < $nuevoContratoDesde
                || ($nuevoContratoHasta && $cargoFechaInicio > $nuevoContratoHasta)
            ) {
                $validator->errors()->add(
                    'cargo_fecha_inicio',
                    'La fecha de inicio del cargo debe estar dentro de las fechas del nuevo contrato.',
                );
            }

            return;
        }

        if (! $colaborador->contratos()->exists()) {
            $fechaInicioContrato = $this->input(
                'fecha_ingreso_empresa',
                $colaborador->fecha_ingreso_empresa?->toDateString(),
            );
            $fechaFinContrato = $this->input(
                'fecha_retiro_empresa',
                $colaborador->fecha_retiro_empresa?->toDateString(),
            );

            if (
                ($fechaInicioContrato && $cargoFechaInicio < $fechaInicioContrato)
                || ($fechaFinContrato && $cargoFechaInicio > $fechaFinContrato)
            ) {
                $validator->errors()->add(
                    'cargo_fecha_inicio',
                    'La fecha de inicio del cargo debe estar dentro de las fechas del contrato.',
                );
            }

            return;
        }

        $fechaFinContrato = $this->input('fecha_retiro_empresa');
        if ($fechaFinContrato && $cargoFechaInicio > $fechaFinContrato) {
            $validator->errors()->add(
                'cargo_fecha_inicio',
                'La fecha de inicio del cargo no puede ser posterior al vencimiento del contrato.',
            );

            return;
        }

        // Regla de contrato/prórroga: la fecha debe pertenecer al periodo del
        // contrato o a una prórroga registrada (ver Colaborador::periodoCargoParaFecha).
        if ($colaborador->periodoCargoParaFecha($cargoFechaInicio) === null) {
            $tieneProrrogas = $colaborador->prorrogas->contains(fn ($p) => $p->tipo === 'prorroga');

            $validator->errors()->add(
                'cargo_fecha_inicio',
                $tieneProrrogas
                    ? 'La fecha no está dentro de las fechas estipuladas del contrato ni de las prórrogas registradas.'
                    : 'No existe una prórroga, por lo tanto no puede guardar esa fecha porque no está dentro de las fechas estipuladas.'
            );
        }
    }
}
