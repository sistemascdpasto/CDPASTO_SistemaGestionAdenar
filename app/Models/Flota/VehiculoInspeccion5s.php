<?php

namespace App\Models\Flota;

use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehiculoInspeccion5s extends Model
{
    protected $table = 'vehiculo_inspecciones_5s';

    protected $fillable = [
        'modulacion_id',
        'modulacion_item_id',
        'placa',
        'fecha',
        'centro',
        'colaborador_id',
        'colaborador_nombres',
        'colaborador_cedula',
        // Seiri — Clasificar
        'seiri_ok',
        'seiri_observacion',
        // Seiton — Ordenar
        'seiton_ok',
        'seiton_observacion',
        // Seiso — Limpiar
        'seiso_ok',
        'seiso_observacion',
        // Seiketsu — Estandarizar
        'seiketsu_ok',
        'seiketsu_observacion',
        // Shitsuke — Sostener
        'shitsuke_ok',
        'shitsuke_observacion',
        // General
        'observaciones_generales',
        'evidencias',
    ];

    protected function casts(): array
    {
        return [
            'fecha'         => 'date:Y-m-d',
            'seiri_ok'      => 'boolean',
            'seiton_ok'     => 'boolean',
            'seiso_ok'      => 'boolean',
            'seiketsu_ok'   => 'boolean',
            'shitsuke_ok'   => 'boolean',
            'evidencias'    => 'array',
        ];
    }

    // ── Relaciones ────────────────────────────────────────────────────────────

    public function modulacion(): BelongsTo
    {
        return $this->belongsTo(Modulacion::class);
    }

    public function modulacionItem(): BelongsTo
    {
        return $this->belongsTo(ModulacionItem::class);
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    // ── Helpers de negocio ────────────────────────────────────────────────────

    /**
     * Puntaje 5S: número de ítems marcados OK (0–5).
     */
    public function puntaje(): int
    {
        return collect([
            $this->seiri_ok,
            $this->seiton_ok,
            $this->seiso_ok,
            $this->seiketsu_ok,
            $this->shitsuke_ok,
        ])->filter()->count();
    }

    /**
     * Porcentaje de cumplimiento (0–100).
     */
    public function porcentaje(): int
    {
        return intval(round(($this->puntaje() / 5) * 100));
    }

    /**
     * Las cinco S como array listo para serializar.
     *
     * @return array<string, array{ok: bool, observacion: string|null, label: string, descripcion: string}>
     */
    public function cincoS(): array
    {
        return [
            'seiri'    => [
                'ok'          => $this->seiri_ok,
                'observacion' => $this->seiri_observacion,
                'label'       => 'Clasificar (Seiri)',
                'descripcion' => '¿El vehículo contiene únicamente los elementos necesarios para la jornada?',
            ],
            'seiton'   => [
                'ok'          => $this->seiton_ok,
                'observacion' => $this->seiton_observacion,
                'label'       => 'Ordenar (Seiton)',
                'descripcion' => '¿Cada elemento tiene un lugar definido y está en su lugar?',
            ],
            'seiso'    => [
                'ok'          => $this->seiso_ok,
                'observacion' => $this->seiso_observacion,
                'label'       => 'Limpiar (Seiso)',
                'descripcion' => '¿El vehículo se encuentra limpio por dentro y por fuera?',
            ],
            'seiketsu' => [
                'ok'          => $this->seiketsu_ok,
                'observacion' => $this->seiketsu_observacion,
                'label'       => 'Estandarizar (Seiketsu)',
                'descripcion' => '¿Se mantienen los estándares de señalización, EPP y dotación requeridos?',
            ],
            'shitsuke' => [
                'ok'          => $this->shitsuke_ok,
                'observacion' => $this->shitsuke_observacion,
                'label'       => 'Sostener (Shitsuke)',
                'descripcion' => '¿El colaborador conoce y aplica los estándares de forma autónoma?',
            ],
        ];
    }
}
