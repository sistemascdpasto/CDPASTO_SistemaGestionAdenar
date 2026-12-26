<?php

namespace App\Models\Gente;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChecklistPlanPremiacion extends Model
{
    protected $table = 'checklist_plan_premiacion';

    protected $fillable = [
        'colaborador_id',
        'mes',
        'anio',
        'dpo_ok',
        'dpo_observacion',
        'malas_marcaciones_ok',
        'malas_marcaciones_observacion',
        'cl_pre',
        'cl_post',
        'novedades_ok',
        'novedades_observacion',
        'ausentismo_ok',
        'ausentismo_manualizado',
        'ausentismo_observacion',
        'ausentismo_ud_ok',
        'llegadas_tarde_ok',
        'pausas_activas_ok',
        'epp_ok',
        'updated_by',
    ];

    protected $casts = [
        'mes'           => 'integer',
        'anio'          => 'integer',
        'dpo_ok'        => 'boolean',
        'malas_marcaciones_ok' => 'boolean',
        'cl_pre'        => 'boolean',
        'cl_post'       => 'boolean',
        'novedades_ok'  => 'boolean',
        'ausentismo_ok' => 'boolean',
        'ausentismo_manualizado' => 'boolean',
        'ausentismo_ud_ok' => 'boolean',
        'llegadas_tarde_ok' => 'boolean',
        'pausas_activas_ok' => 'boolean',
        'epp_ok'        => 'boolean',
    ];

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class, 'colaborador_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
