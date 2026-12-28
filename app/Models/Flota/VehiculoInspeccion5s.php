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
        'fecha',
        'fecha_hora',
        'centro',
        'colaborador_id',
        'kilometraje_actual',
        'kilometraje_diario_id',
        'firma_conductor',
        'firmado_conductor_at',
        'usuario_flota_id',
        'firma_flota',
        'firmado_flota_at',
        'estado',
        'observaciones_generales',
        // Compatibilidad temporal con datos/llamadas anteriores a la reestructuración.
        'evidencias',
        'firma_conductor_path',
        'nombre_firma_conductor',
        'firma_conductor_user_id',
        'firma_flota_path',
        'nombre_firma_flota',
        'firma_flota_user_id',
        'colaborador_rescate_id',
    ];

    protected function casts(): array
    {
        return [
            'fecha'         => 'date:Y-m-d',
            'fecha_hora' => 'datetime',
            'kilometraje_actual' => 'integer',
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
        return $this->belongsTo(Vehiculo::class, 'vehiculo_id')->withTrashed();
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

    public function asignaciones(): HasMany
    {
        return $this->hasMany(VehiculoInspeccion5sAsignacion::class, 'inspeccion_id')
            ->orderBy('asignado_en')
            ->orderBy('id');
    }

    public function getColaboradorRescateIdAttribute(): ?int
    {
        $colaborador = $this->colaboradorRescateActual();

        return $colaborador?->id ? (int) $colaborador->id : null;
    }

    public function setColaboradorRescateIdAttribute(?int $value): void
    {
        if (! $this->exists || $value === null) {
            return;
        }

        $this->tripulantes()->firstOrCreate(['colaborador_id' => $value]);
    }

    public function getColaboradorRescateNombresAttribute(): ?string
    {
        $colaborador = $this->colaboradorRescateActual();

        return $colaborador
            ? trim("{$colaborador->nombres} {$colaborador->apellidos}")
            : null;
    }

    public function setColaboradorRescateNombresAttribute(?string $value): void
    {
        // El nombre se obtiene del perfil del colaborador relacionado.
    }

    public function getColaboradorRescateCedulaAttribute(): ?string
    {
        return $this->colaboradorRescateActual()?->cedula;
    }

    public function setColaboradorRescateCedulaAttribute(?string $value): void
    {
        // La cédula se obtiene del perfil del colaborador relacionado.
    }

    private function colaboradorRescateActual(): ?Colaborador
    {
        $asignacion = $this->asignaciones()
            ->whereRaw("LOWER(TRIM(tipo)) = ?", ['rescate'])
            ->whereNull('reemplazado_en')
            ->whereHas('evaluacion', fn ($query) => $query->where('estado', '!=', 'no_aplica'))
            ->with('colaborador')
            ->latest('asignado_en')
            ->first();

        if ($asignacion?->colaborador) {
            return $asignacion->colaborador;
        }

        if ($this->asignaciones()->exists()) {
            return null;
        }

        return $this->tripulantes()
            ->where('colaborador_id', '!=', $this->colaborador_id)
            ->with('colaborador')
            ->first()
            ?->colaborador;
    }

    public function getPlacaAttribute(): ?string
    {
        return $this->vehiculo?->placa;
    }

    public function getColaboradorNombresAttribute(): ?string
    {
        return $this->colaborador?->nombre_completo;
    }

    public function getColaboradorCedulaAttribute(): ?string
    {
        return $this->colaborador?->cedula;
    }

    public function getEvidenciasAttribute(): array
    {
        if (! $this->relationLoaded('evidenciasRelativas')) {
            $this->load('evidenciasRelativas');
        }

        return $this->evidenciasRelativas
            ->pluck('archivo_path')
            ->filter()
            ->values()
            ->all();
    }

    public function setEvidenciasAttribute(mixed $value): void
    {
        if (! $this->exists || ! is_array($value)) {
            return;
        }

        $rutas = array_values(array_unique(array_filter($value, 'is_string')));
        $this->evidenciasRelativas()->whereNotIn('archivo_path', $rutas ?: [''])->delete();

        foreach ($rutas as $ruta) {
            $this->evidenciasRelativas()->firstOrCreate(
                ['archivo_path' => $ruta],
                ['nombre_original' => basename($ruta)]
            );
        }
    }

    public function getFirmaConductorPathAttribute(): ?string
    {
        return $this->firma_conductor;
    }

    public function setFirmaConductorPathAttribute(?string $value): void
    {
        $this->attributes['firma_conductor'] = $value;
    }

    public function getFirmaFlotaPathAttribute(): ?string
    {
        return $this->firma_flota;
    }

    public function setFirmaFlotaPathAttribute(?string $value): void
    {
        $this->attributes['firma_flota'] = $value;
    }

    public function getNombreFirmaConductorAttribute(): ?string
    {
        return $this->colaborador?->user?->name
            ?? $this->colaborador?->nombre_completo;
    }

    public function setNombreFirmaConductorAttribute(?string $value): void
    {
        // El nombre se obtiene del colaborador relacionado.
    }

    public function getNombreFirmaFlotaAttribute(): ?string
    {
        return $this->usuarioFlota?->name;
    }

    public function setNombreFirmaFlotaAttribute(?string $value): void
    {
        // El nombre de Flota se obtiene del usuario relacionado.
    }

    public function getFirmaConductorUserIdAttribute(): ?int
    {
        return $this->colaborador?->user_id ? (int) $this->colaborador->user_id : null;
    }

    public function setFirmaConductorUserIdAttribute(?int $value): void
    {
        // El firmante conductor se relaciona mediante colaborador_id.
    }

    public function getFirmaFlotaUserIdAttribute(): ?int
    {
        return $this->usuario_flota_id ? (int) $this->usuario_flota_id : null;
    }

    public function setFirmaFlotaUserIdAttribute(?int $value): void
    {
        if ($value !== null) {
            $this->attributes['usuario_flota_id'] = $value;
        }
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
