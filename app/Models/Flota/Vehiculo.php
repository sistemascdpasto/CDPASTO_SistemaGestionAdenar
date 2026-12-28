<?php

namespace App\Models\Flota;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehiculo extends Model
{
    use SoftDeletes;

    protected $table = 'vehiculos';

    protected $fillable = [
        'centro',
        'placa',
        'truck_type',
        'modelo',
        'capacidad_pallets',
        'capacidad_carga_kg',
        'meta_km_gl',
        'imagen',
        'is_active',
        'novedad_no_disponible',
        'fecha_vencimiento_soat',
        'fecha_vencimiento_tecnomecanica',
        'soat_alerta_enviada_para',
        'tecnomecanica_alerta_enviada_para',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'capacidad_pallets' => 'integer',
            'capacidad_carga_kg' => 'integer',
            'meta_km_gl' => 'decimal:2',
            'fecha_vencimiento_soat' => 'date:Y-m-d',
            'fecha_vencimiento_tecnomecanica' => 'date:Y-m-d',
            'soat_alerta_enviada_para' => 'date:Y-m-d',
            'tecnomecanica_alerta_enviada_para' => 'date:Y-m-d',
        ];
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(VehiculoDocumento::class);
    }

    public function actasTaller(): HasMany
    {
        return $this->hasMany(ActaTaller::class);
    }

    public function disponibilidadHistorial(): HasMany
    {
        return $this->hasMany(VehiculoDisponibilidadHistorial::class);
    }
}
