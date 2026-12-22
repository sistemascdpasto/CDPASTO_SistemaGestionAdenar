<?php

namespace App\Models\Flota;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class VehiculoInspeccion5sAsignacion extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_asignaciones';

    protected $fillable = [
        'inspeccion_id',
        'colaborador_id',
        'tipo',
        'asignado_en',
        'reemplazado_en',
        'asignado_por',
    ];

    protected function casts(): array
    {
        return [
            'asignado_en' => 'datetime',
            'reemplazado_en' => 'datetime',
        ];
    }

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'inspeccion_id');
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function asignadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_por');
    }

    public function evaluacion(): HasOne
    {
        return $this->hasOne(VehiculoInspeccion5sEvaluacion::class, 'asignacion_id');
    }
}
