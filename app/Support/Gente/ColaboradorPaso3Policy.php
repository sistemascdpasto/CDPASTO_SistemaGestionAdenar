<?php

namespace App\Support\Gente;

use App\Models\Seguridad\Colaborador;

class ColaboradorPaso3Policy
{
    public static function cambiaEstado(Colaborador $colaborador, bool $estadoSolicitado): bool
    {
        return (bool) $colaborador->is_active !== $estadoSolicitado;
    }

    public static function debeCrearContrato(
        Colaborador $colaborador,
        bool $solicitaNuevoContrato,
        bool $cambioEstado,
        bool $estadoSolicitado = true,
    ): bool {
        return $solicitaNuevoContrato
            || $colaborador->esReingreso()
            || ($cambioEstado && $estadoSolicitado);
    }
}
