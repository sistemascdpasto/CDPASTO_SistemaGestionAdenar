<?php

namespace App\Models\Flota;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5sEvidencia extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_evidencias';

    protected $fillable = [
        'inspeccion_id',
        'evaluacion_id',
        'archivo_path',
        'nombre_original',
    ];

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'inspeccion_id');
    }

    public function evaluacion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5sEvaluacion::class, 'evaluacion_id');
    }
}
