<?php

namespace App\Models\Seguridad;

use App\Models\Gente\ColaboradorContrato;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ColaboradorDocumento extends Model
{
    use SoftDeletes;

    protected $table = 'colaborador_documentos';

    protected $fillable = [
        'colaborador_id',
        'contrato_id',
        'campo',
        'path',
        'nombre_original',
        'tipo_contrato',
        'fecha_documento',
    ];

    protected function casts(): array
    {
        return [
            'fecha_documento' => 'date:Y-m-d',
        ];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(ColaboradorContrato::class, 'contrato_id');
    }
}
