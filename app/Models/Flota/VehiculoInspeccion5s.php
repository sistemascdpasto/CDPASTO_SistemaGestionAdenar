<?php

namespace App\Models\Flota;

use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VehiculoInspeccion5s extends Model
{
    protected $table = 'vehiculo_inspecciones_5s';

    public const CRITERIOS = [
        's1_c1' => [
            'etapa' => 'S1 – CLASIFICAR',
            'descripcion' => 'La cabina está libre de objetos innecesarios o ajenos a la operación.',
        ],
        's1_c2' => [
            'etapa' => 'S1 – CLASIFICAR',
            'descripcion' => 'Se retiraron residuos, elementos dañados o materiales que no se utilizan.',
        ],
        's2_c1' => [
            'etapa' => 'S2 – ORDENAR',
            'descripcion' => 'Herramientas, equipos y accesorios están organizados y asegurados.',
        ],
        's2_c2' => [
            'etapa' => 'S2 – ORDENAR',
            'descripcion' => 'Documentos y elementos de uso frecuente están ubicados en un lugar definido.',
        ],
        's3_c1' => [
            'etapa' => 'S3 – LIMPIAR',
            'descripcion' => 'La cabina, tablero, asientos y superficies interiores están limpios.',
        ],
        's3_c2' => [
            'etapa' => 'S3 – LIMPIAR',
            'descripcion' => 'El exterior del vehículo y los espejos se encuentran limpios.',
        ],
        's3_c3' => [
            'etapa' => 'S3 – LIMPIAR',
            'descripcion' => 'La zona de carga está limpia y libre de residuos.',
        ],
        's4_c1' => [
            'etapa' => 'S4 – ESTANDARIZAR',
            'descripcion' => 'Los elementos de seguridad y emergencia están organizados y accesibles.',
        ],
        's4_c2' => [
            'etapa' => 'S4 – ESTANDARIZAR',
            'descripcion' => 'Se mantienen las condiciones de orden y limpieza establecidas.',
        ],
        's5_c1' => [
            'etapa' => 'S5 – DISCIPLINA',
            'descripcion' => 'El conductor realiza y mantiene hábitos de orden y limpieza diariamente.',
        ],
        's5_c2' => [
            'etapa' => 'S5 – DISCIPLINA',
            'descripcion' => 'El conductor reporta oportunamente daños, faltantes o condiciones fuera del estándar.',
        ],
    ];

    protected $fillable = [
        'modulacion_id',
        'modulacion_item_id',
        'vehiculo_id',
        'placa',
        'fecha',
        'fecha_hora',
        'centro',
        'colaborador_id',
        'colaborador_nombres',
        'colaborador_cedula',
        'kilometraje_actual',
        'kilometraje_diario_id',
        'firma_conductor',
        'firmado_conductor_at',
        'usuario_flota_id',
        'firma_flota',
        'firmado_flota_at',
        'estado',
        'observaciones_generales',
    ];

    protected function casts(): array
    {
        return [
            'fecha'         => 'date:Y-m-d',
            'fecha_hora' => 'datetime',
            'kilometraje_actual' => 'decimal:2',
            'firmado_conductor_at' => 'datetime',
            'firmado_flota_at' => 'datetime',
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

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'vehiculo_id');
    }

    public function kilometrajeDiario(): BelongsTo
    {
        return $this->belongsTo(VehiculoKilometroDiario::class, 'kilometraje_diario_id');
    }

    public function usuarioFlota(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_flota_id');
    }

    public function respuestas(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sRespuesta::class, 'inspeccion_id');
    }

    public function criterios(): HasMany
    {
        return $this->respuestas();
    }

    public function evidenciasRelativas(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sEvidencia::class, 'inspeccion_id');
    }

    public function tripulantes(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sTripulante::class, 'inspeccion_id');
    }

    // ── Helpers de negocio ────────────────────────────────────────────────────

    /**
     * Puntaje 5S: número de ítems marcados Sí (0–11).
     */
    public function puntaje(): int
    {
        return $this->respuestas
            ->filter(fn (VehiculoInspeccion5sRespuesta $respuesta) => (bool) $respuesta->resultado)
            ->count();
    }

    /**
     * Porcentaje de cumplimiento (0–100).
     */
    public function porcentaje(): int
    {
        return intval(round(($this->puntaje() / count(self::CRITERIOS)) * 100));
    }

    public static function criterioKeys(): array
    {
        return array_keys(self::CRITERIOS);
    }

    public static function catalogoCriterios(): array
    {
        return collect(self::CRITERIOS)
            ->map(fn (array $metadata, string $key) => ['key' => $key, ...$metadata])
            ->values()
            ->all();
    }

    public function cincoS(): array
    {
        $criterios = $this->criterios->keyBy('criterio');

        return collect(self::CRITERIOS)
            ->mapWithKeys(function (array $metadata, string $key) use ($criterios): array {
                $criterio = $criterios->get($key);

                return [$key => [
                    'ok' => (bool) ($criterio?->resultado ?? true),
                    'accion_correctiva' => $criterio?->accion_correctiva,
                    ...$metadata,
                ]];
            })
            ->all();
    }
}
