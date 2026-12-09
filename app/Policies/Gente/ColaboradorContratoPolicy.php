<?php

namespace App\Policies\Gente;

use App\Enums\Role;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use App\Models\User;

class ColaboradorContratoPolicy
{
    public function viewAnyContracts(User $user): bool
    {
        return $this->puedeAcceder($user);
    }

    public function viewContract(User $user, Colaborador $colaborador): bool
    {
        return $this->puedeAcceder($user);
    }

    /**
     * Subir, reemplazar o eliminar el archivo de un documento, prórroga o preaviso.
     * No requiere que el contrato esté activo — un PDF se puede adjuntar a un
     * contrato histórico o finalizado mientras el colaborador no esté finalizado.
     */
    public function manageContractFiles(User $user, Colaborador $colaborador): bool
    {
        return $this->puedeAcceder($user) && ! $colaborador->tieneFinalizacionConfirmada();
    }

    public function updateContract(
        User $user,
        Colaborador $colaborador,
        ?ColaboradorContrato $contrato = null,
    ): bool {
        if (! $this->puedeAcceder($user) || ! $this->pertenece($colaborador, $contrato)) {
            return false;
        }

        $contrato ??= $colaborador->contratos()->reorder()
            ->orderByRaw("estado = 'activo' desc")
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();

        if ($contrato && $this->estaFinalizado($contrato)) {
            return false;
        }

        if ($colaborador->tieneFinalizacionConfirmada()) {
            return false;
        }

        return $this->esAdministrador($user)
            || ($colaborador->is_active
                && ! $colaborador->tieneFinalizacionConfirmada()
                && (! $contrato || $contrato->estado === 'activo'));
    }

    public function deleteContract(
        User $user,
        Colaborador $colaborador,
        ?ColaboradorContrato $contrato = null,
    ): bool {
        return $this->updateContract($user, $colaborador, $contrato);
    }

    public function deleteContractHistory(
        User $user,
        Colaborador $colaborador,
        ColaboradorContrato $contrato,
    ): bool {
        if (! $this->puedeAcceder($user) || ! $this->pertenece($colaborador, $contrato)) {
            return false;
        }

        return $this->estaFinalizado($contrato)
            ? $this->esAdministrador($user)
            : $this->deleteContract($user, $colaborador, $contrato);
    }

    public function finalizeContract(
        User $user,
        Colaborador $colaborador,
        ?ColaboradorContrato $contrato = null,
    ): bool {
        return $this->puedeAcceder($user) && $this->pertenece($colaborador, $contrato);
    }

    public function reenterContract(User $user, Colaborador $colaborador): bool
    {
        // Activar siempre está permitido a quien tenga acceso al módulo,
        // sin importar si tiene contratos previos o finalización confirmada.
        // El wizard de paso 3 gestiona la lógica interna del reingreso.
        return $this->puedeAcceder($user) && ! $colaborador->is_active;
    }

    public function updateContractCargo(
        User $user,
        Colaborador $colaborador,
        ColaboradorCargo $cargo,
    ): bool {
        return $this->puedeEditarCargo($user, $colaborador, $cargo);
    }

    public function deleteContractCargo(
        User $user,
        Colaborador $colaborador,
        ColaboradorCargo $cargo,
    ): bool {
        return $this->puedeEditarCargo($user, $colaborador, $cargo);
    }

    private function puedeAcceder(User $user): bool
    {
        return $user->hasAnyRole([
            Role::Administrador->value,
            Role::Gente->value,
            Role::Contratos->value,
        ]);
    }

    private function esAdministrador(User $user): bool
    {
        return $user->hasRole(Role::Administrador->value);
    }

    private function pertenece(Colaborador $colaborador, ?ColaboradorContrato $contrato): bool
    {
        return $contrato === null || (int) $contrato->colaborador_id === (int) $colaborador->id;
    }

    private function estaFinalizado(ColaboradorContrato $contrato): bool
    {
        if ($contrato->estado === 'finalizado' || $contrato->fecha_finalizacion !== null) {
            return true;
        }

        if ($contrato->relationLoaded('prorrogas')) {
            return $contrato->prorrogas->contains('tipo', 'finalizacion');
        }

        return $contrato->prorrogas()->where('tipo', 'finalizacion')->exists();
    }

    private function puedeEditarCargo(User $user, Colaborador $colaborador, ColaboradorCargo $cargo): bool
    {
        if (! $this->puedeAcceder($user) || (int) $cargo->colaborador_id !== (int) $colaborador->id) {
            return false;
        }

        if ($colaborador->tieneFinalizacionConfirmada() || $this->perteneceAContratoFinalizado($colaborador, $cargo)) {
            return false;
        }

        if ($this->esAdministrador($user)) {
            return true;
        }

        $contratoActual = $colaborador->contratos()->reorder()
            ->where('estado', 'activo')
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();

        if (! $colaborador->is_active || $colaborador->tieneFinalizacionConfirmada() || ! $contratoActual) {
            return false;
        }

        return $cargo->fecha_inicio
            ? $contratoActual->fecha_inicio
                && $cargo->fecha_inicio->greaterThanOrEqualTo($contratoActual->fecha_inicio)
            : $cargo->estado === 'ACTIVO';
    }

    private function perteneceAContratoFinalizado(Colaborador $colaborador, ColaboradorCargo $cargo): bool
    {
        if (! $cargo->fecha_inicio) {
            return false;
        }

        $contrato = $colaborador->contratos()
            ->reorder()
            ->with('prorrogas')
            ->whereDate('fecha_inicio', '<=', $cargo->fecha_inicio->toDateString())
            ->orderByDesc('fecha_inicio')
            ->orderByDesc('id')
            ->first();

        if (! $contrato || ! $this->estaFinalizado($contrato)) {
            return false;
        }

        $fechaFin = $contrato->fecha_finalizacion
            ?? $contrato->prorrogas->firstWhere('tipo', 'finalizacion')?->fecha_nueva
            ?? $contrato->fecha_fin;

        return $fechaFin === null || $cargo->fecha_inicio->lessThanOrEqualTo($fechaFin);
    }
}
