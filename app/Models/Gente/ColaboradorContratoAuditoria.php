<?php

namespace App\Models\Gente;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ColaboradorContratoAuditoria extends Model
{
    protected $table = 'colaborador_contrato_auditorias';

    protected $fillable = [
        'colaborador_id',
        'contrato_id',
        'usuario_id',
        'entidad',
        'entidad_id',
        'accion',
        'cambios',
    ];

    protected function casts(): array
    {
        return [
            'cambios' => 'array',
        ];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class)->withTrashed();
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(ColaboradorContrato::class, 'contrato_id')->withTrashed();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
