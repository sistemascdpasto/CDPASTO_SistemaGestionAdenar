<?php

namespace App\Models\Flota;

use App\Models\User;
use App\Models\Seguridad\Colaborador;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VehiculoInspeccion5sEvaluacion extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_evaluaciones';

    protected $fillable = [
        'asignacion_id',
        'realizado_por_colaborador_id',
        'estado',
        'puntaje',
        'porcentaje',
        'fecha_realizacion',
        'observaciones',
        'firma_conductor',
        'firmado_conductor_at',
        'firma_flota',
        'firmado_flota_at',
        'usuario_flota_id',
        'kilometraje_actual',
        'kilometraje_segunda_jornada',
    ];

    protected function casts(): array
    {
        return [
            'fecha_realizacion' => 'datetime',
            'firmado_conductor_at' => 'datetime',
            'firmado_flota_at' => 'datetime',
            'kilometraje_actual' => 'integer',
            'kilometraje_segunda_jornada' => 'integer',
            'puntaje' => 'integer',
            'porcentaje' => 'decimal:2',
        ];
    }

    public function asignacion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5sAsignacion::class, 'asignacion_id');
    }

    public function usuarioFlota(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_flota_id');
    }

    public function realizadoPor(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class, 'realizado_por_colaborador_id');
    }

    public function respuestas(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sRespuesta::class, 'evaluacion_id');
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sEvidencia::class, 'evaluacion_id');
    }
}
