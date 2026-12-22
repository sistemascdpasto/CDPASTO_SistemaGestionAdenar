<?php

namespace App\Models\Reparto;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Sac extends Model
{
    use HasFactory;

    protected $table = 'sac';

    protected $fillable = [
        'anio',
        'numero_caso_estandar',
        'nombre_cuenta',
        'nombre_contacto',
        'fecha',
        'descripcion',
        'fecha_resuelto',
        'comentario',
        'aplica',
        'mes',
        'subcategoria',
        'motivo_queja',
        'placa',
        'responsable',
        'documento_transporte',
        'modulacion_id',
        'modulacion_item_id',
        'plan_accion',
        'tiempo_cierre_caso',
        'porcentaje_si_no',
        'cumplimiento_cierre',
        'ytd',
        'hora',
    ];

    protected function casts(): array
    {
        return [
            'fecha'          => 'date:Y-m-d',
            'fecha_resuelto' => 'date:Y-m-d',
        ];
    }
}
