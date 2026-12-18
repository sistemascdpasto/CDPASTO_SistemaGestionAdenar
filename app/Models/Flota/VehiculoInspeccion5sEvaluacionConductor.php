<?php

namespace App\Models\Flota;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5sEvaluacionConductor extends Model
{
    protected $table = 'vehiculo_inspeccion_5s_evaluaciones_conductores';

    protected $fillable = [
        'vehiculo_inspeccion_5s_id',
        'colaborador_id',
        'colaborador_nombres',
        'colaborador_cedula',
        'responsable_id',
        'criterios',
    ];

    protected function casts(): array
    {
        return [
            'criterios' => 'array',
        ];
    }

    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(VehiculoInspeccion5s::class, 'vehiculo_inspeccion_5s_id');
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function puntaje(): int
    {
        return collect($this->criterios)
            ->filter(fn (array $criterio) => (bool) ($criterio['resultado'] ?? false))
            ->count();
    }

    public function porcentaje(): int
    {
        return intval(round(($this->puntaje() / count(VehiculoInspeccion5s::CRITERIOS)) * 100));
    }
}
