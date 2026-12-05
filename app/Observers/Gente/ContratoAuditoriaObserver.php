<?php

namespace App\Observers\Gente;

use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\ColaboradorContratoAuditoria;
use App\Models\Gente\ContratoProrroga;
use App\Models\Gente\Preaviso;
use App\Models\Seguridad\ColaboradorDocumento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ContratoAuditoriaObserver
{
    public function created(Model $model): void
    {
        $accion = $model instanceof ContratoProrroga && $model->tipo === 'finalizacion'
            ? 'finalizar'
            : 'crear';

        $this->registrar($model, $accion);
    }

    public function updated(Model $model): void
    {
        if ($model instanceof ColaboradorContrato
            && $model->estado === 'finalizado'
            && $model->wasChanged(['estado', 'fecha_finalizacion'])) {
            return;
        }

        $campos = array_values(array_diff(array_keys($model->getChanges()), ['updated_at']));
        if ($campos) {
            $this->registrar($model, 'editar', ['campos' => $campos]);
        }
    }

    public function deleted(Model $model): void
    {
        $this->registrar($model, 'eliminar');
    }

    private function registrar(Model $model, string $accion, array $cambios = []): void
    {
        if ($model instanceof ColaboradorDocumento
            && ! $model->contrato_id
            && ! in_array($model->campo, ['documento_contrato', 'documento_preaviso_terminacion'], true)) {
            return;
        }

        [$entidad, $colaboradorId, $contratoId] = match (true) {
            $model instanceof ColaboradorContrato => [
                'contrato',
                $model->colaborador_id,
                $model->isForceDeleting() ? null : $model->id,
            ],
            $model instanceof ContratoProrroga => ['prorroga', $model->colaborador_id, $model->contrato_id],
            $model instanceof Preaviso => [
                'preaviso',
                $model->colaborador_id,
                $model->contrato_id ?? $model->prorroga?->contrato_id,
            ],
            $model instanceof ColaboradorDocumento => ['documento', $model->colaborador_id, $model->contrato_id],
            default => [null, null, null],
        };

        if (! $entidad) {
            return;
        }

        ColaboradorContratoAuditoria::create([
            'colaborador_id' => $colaboradorId,
            'contrato_id' => $contratoId,
            'usuario_id' => Auth::id() ?? $model->getAttribute('registrado_por'),
            'entidad' => $entidad,
            'entidad_id' => $model->getKey(),
            'accion' => $accion,
            'cambios' => $cambios ?: null,
        ]);
    }
}
