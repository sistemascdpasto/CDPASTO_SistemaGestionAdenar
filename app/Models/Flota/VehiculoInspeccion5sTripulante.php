<?php

namespace App\Models\Flota;

use App\Models\Seguridad\Colaborador;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5sTripulante extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_tripulantes';

    protected $fillable = [
        'inspeccion_id',
        'colaborador_id',
    ];

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'inspeccion_id');
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }
}
