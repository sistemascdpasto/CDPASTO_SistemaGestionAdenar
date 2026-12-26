<?php

namespace App\Models\Gente;

use Illuminate\Database\Eloquent\Model;

class PlanPremiacionGenteConfiguracion extends Model
{
    public const MODO_ACTUAL = 'actual';
    public const MODO_MANUAL = 'manual';
    public const MODO_AUTOMATICO = 'automatico';

    protected $table = 'plan_premiacion_gente_configuraciones';

    protected $fillable = [
        'centro',
        'mes',
        'anio',
        'modo_gente',
        'updated_by',
    ];

    protected $casts = [
        'mes' => 'integer',
        'anio' => 'integer',
    ];
}
