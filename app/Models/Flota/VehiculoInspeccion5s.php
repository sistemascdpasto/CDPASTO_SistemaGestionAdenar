<?php

namespace App\Models\Flota;

use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VehiculoInspeccion5s extends Model
{
    protected $table = 'vehiculo_inspecciones_5s';

    private const CRITERIOS = [
        'seiri' => [
            'label' => 'Clasificar (Seiri)',
            'descripcion' => '¿El vehículo contiene únicamente los elementos necesarios para la jornada?',
        ],
        'seiton' => [
            'label' => 'Ordenar (Seiton)',
            'descripcion' => '¿Cada elemento tiene un lugar definido y está en su lugar?',
        ],
        'seiso' => [
            'label' => 'Limpiar (Seiso)',
            'descripcion' => '¿El vehículo se encuentra limpio por dentro y por fuera?',
        ],
        'seiketsu' => [
            'label' => 'Estandarizar (Seiketsu)',
            'descripcion' => '¿Se mantienen los estándares de señalización, EPP y dotación requeridos?',
        ],
        'shitsuke' => [
            'label' => 'Sostener (Shitsuke)',
            'descripcion' => '¿El colaborador conoce y aplica los estándares de forma autónoma?',
        ],
    ];

    protected $fillable = [
        'modulacion_id',
        'modulacion_item_id',
        'placa',
        'fecha',
        'centro',
        'colaborador_id',
        'colaborador_nombres',
        'colaborador_cedula',
        'observaciones_generales',
        'evidencias',
    ];

    protected function casts(): array
    {
        return [
            'fecha'         => 'date:Y-m-d',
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

    public function criterios(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sCriterio::class, 'vehiculo_inspeccion_5s_id');
    }

    // ── Helpers de negocio ────────────────────────────────────────────────────

    /**
     * Puntaje 5S: número de ítems marcados OK (0–5).
     */
    public function puntaje(): int
    {
        return $this->criterios->where('resultado', true)->count();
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
     * @return array<string, array{ok: bool, accion_correctiva: string|null, responsable_nombre: string|null, label: string, descripcion: string}>
     */
    public function cincoS(): array
    {
        $criterios = $this->criterios->keyBy('criterio');

        return collect(self::CRITERIOS)
            ->mapWithKeys(function (array $metadata, string $key) use ($criterios): array {
                $criterio = $criterios->get($key);

                return [$key => [
                    'ok' => (bool) ($criterio?->resultado ?? true),
                    'accion_correctiva' => $criterio?->accion_correctiva,
                    'responsable_nombre' => $criterio?->responsable?->name,
                    ...$metadata,
                ]];
            })
            ->all();
    }
}
