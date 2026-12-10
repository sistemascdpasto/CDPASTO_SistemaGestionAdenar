<?php

namespace App\Models\Flota;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5sCriterio extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_criterios';

    protected $fillable = [
        'vehiculo_inspeccion_5s_id',
        'criterio',
        'resultado',
        'accion_correctiva',
        'responsable_id',
    ];

    protected function casts(): array
    {
        return [
            'resultado' => 'boolean',
        ];
    }

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'vehiculo_inspeccion_5s_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }
}
