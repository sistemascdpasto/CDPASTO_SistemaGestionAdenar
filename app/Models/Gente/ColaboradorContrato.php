<?php

namespace App\Models\Gente;

use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ColaboradorContrato extends Model
{
    use SoftDeletes;

    protected $table = 'colaborador_contratos';

    protected $fillable = [
        'colaborador_id',
        'tipo_contrato',
        'tipo_contrato_otro',
        'cargo',
        'area',
        'fecha_inicio',
        'fecha_fin',
        'fecha_finalizacion',
        'estado',
        'observaciones',
        'registrado_por',
    ];

    protected $casts = [
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin'    => 'date:Y-m-d',
        'fecha_finalizacion' => 'date:Y-m-d',
    ];

    protected function setAreaAttribute(?string $value): void
    {
        $this->attributes['area'] = OpcionCatalogo::normalizarArea($value);
    }

    protected static function booted(): void
    {
        static::created(function (ColaboradorContrato $contrato): void {
            if ($contrato->fecha_fin) {
                Preaviso::firstOrCreate(
                    [
                        'contrato_id' => $contrato->id,
                        'prorroga_id' => null,
                    ],
                    [
                        'colaborador_id' => $contrato->colaborador_id,
                        'fecha'          => $contrato->fecha_fin,
                        'fecha_desde'    => $contrato->fecha_inicio,
                        'fecha_hasta'    => $contrato->fecha_fin,
                    ]
                );
            }
        });

        static::updated(function (ColaboradorContrato $contrato): void {
            if ($contrato->wasChanged(['fecha_inicio', 'fecha_fin']) && $contrato->fecha_fin) {
                $contrato->preavisos()->whereNull('prorroga_id')->get()->each(
                    fn (Preaviso $preaviso) => $preaviso->update([
                        'fecha'       => $contrato->fecha_fin,
                        'fecha_desde' => $contrato->fecha_inicio,
                        'fecha_hasta' => $contrato->fecha_fin,
                    ]),
                );
            }
        });

        static::deleting(function (ColaboradorContrato $contrato): void {
            if (! $contrato->isForceDeleting()) {
                $contrato->prorrogas->each->delete();
                $contrato->preavisos()->get()->each->delete();
                ColaboradorDocumento::query()->where('contrato_id', $contrato->id)->get()->each->delete();

                return;
            }

            $contrato->preavisos()->withTrashed()->get()->each->forceDelete();
            $contrato->prorrogas()->withTrashed()->get()->each->forceDelete();
            $documentos = ColaboradorDocumento::withTrashed()->where('contrato_id', $contrato->id)->get();
            foreach ($documentos as $doc) {
                if ($doc->path && Storage::disk('private')->exists($doc->path)) {
                    Storage::disk('private')->delete($doc->path);
                }
                $doc->forceDelete();
            }
        });
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }

    public function prorrogas(): HasMany
    {
        return $this->hasMany(ContratoProrroga::class, 'contrato_id');
    }

    public function preavisos(): HasMany
    {
        return $this->hasMany(Preaviso::class, 'contrato_id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(ColaboradorDocumento::class, 'contrato_id')
            ->where('campo', 'documento_contrato');
    }

    public function archivosAsociados(): HasMany
    {
        return $this->hasMany(ColaboradorDocumento::class, 'contrato_id')->whereNotNull('path');
    }

    public function cantidadArchivosAsociados(): int
    {
        $this->loadMissing([
            'prorrogas:id,contrato_id,documento_path',
            'preavisos:id,contrato_id,documento_path',
            'archivosAsociados:id,contrato_id,path',
        ]);

        return collect([
            ...$this->prorrogas->pluck('documento_path'),
            ...$this->preavisos->pluck('documento_path'),
            ...$this->archivosAsociados->pluck('path'),
        ])->filter()->unique()->count();
    }

    public function esAprendiz(): bool
    {
        return Str::contains(Str::upper($this->tipo_contrato.' '.$this->tipo_contrato_otro), 'APRENDIZ');
    }
}
