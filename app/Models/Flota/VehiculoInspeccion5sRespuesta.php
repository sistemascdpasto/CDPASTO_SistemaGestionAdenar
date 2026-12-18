<?php

namespace App\Models\Flota;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5sRespuesta extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_respuestas';

    protected $fillable = [
        'inspeccion_id',
        'criterio_id',
        'criterio',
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

    public function getCriterioAttribute(): ?string
    {
        $orden = (int) ($this->criterio?->orden ?? 0);
        $claves = [
            1 => 's1_c1', 2 => 's1_c2',
            3 => 's2_c1', 4 => 's2_c2',
            5 => 's3_c1', 6 => 's3_c2', 7 => 's3_c3',
            8 => 's4_c1', 9 => 's4_c2',
            10 => 's5_c1', 11 => 's5_c2',
        ];

        return $claves[$orden] ?? null;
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
}
