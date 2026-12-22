<?php

namespace App\Models\Flota;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;

class VehiculoInspeccion5sRespuesta extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_respuestas';

    protected $fillable = [
        'inspeccion_id',
        'evaluacion_id',
        'criterio_id',
        'criterio',
        'responsable_id',
        'resultado',
        'hallazgo',
        'accion_correctiva',
    ];

    protected function casts(): array
    {
        return [
            'resultado' => 'boolean',
        ];
    }

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'inspeccion_id');
    }

    public function criterio(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5sCriterio::class, 'criterio_id');
    }

    public function evaluacion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5sEvaluacion::class, 'evaluacion_id');
    }

    public function setCriterioAttribute(?string $criterio): void
    {
        $ordenes = [
            's1_c1' => 1, 's1_c2' => 2,
            's2_c1' => 3, 's2_c2' => 4,
            's3_c1' => 5, 's3_c2' => 6, 's3_c3' => 7,
            's4_c1' => 8, 's4_c2' => 9,
            's5_c1' => 10, 's5_c2' => 11,
        ];
        $orden = $ordenes[$criterio] ?? null;
        if ($orden !== null) {
            $this->attributes['criterio_id'] = VehiculoInspeccion5sCriterio::where('orden', $orden)->value('id');
        }
    }

    public function getResponsableIdAttribute(): ?int
    {
        return $this->inspeccion?->usuario_flota_id
            ? (int) $this->inspeccion->usuario_flota_id
            : ($this->inspeccion?->colaborador?->user_id
                ? (int) $this->inspeccion->colaborador->user_id
                : null);
    }

    public function setResponsableIdAttribute(mixed $value): void
    {
        // Compatible with old tests; responsibility is represented by the inspection's actor.
    }

    public function getResponsableAttribute(): ?User
    {
        $userId = $this->responsable_id;
        return $userId ? User::find($userId) : null;
    }
}
