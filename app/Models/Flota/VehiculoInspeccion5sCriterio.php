<?php

namespace App\Models\Flota;

use Illuminate\Database\Eloquent\Model;

class VehiculoInspeccion5sCriterio extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_criterios';

    protected $fillable = [
        'etapa',
        'nombre',
        'descripcion',
        'orden',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'orden' => 'integer',
            'activo' => 'boolean',
        ];
    }
}
