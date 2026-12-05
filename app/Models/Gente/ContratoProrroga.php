<?php

namespace App\Models\Gente;

use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ContratoProrroga extends Model
{
    use SoftDeletes;

    public const MAX_PRORROGAS_INICIALES = 3;

    protected $table = 'contrato_prorrogas';

    protected $fillable = [
        'colaborador_id',
        'contrato_id',
        'registrado_por',
        'fecha_anterior',
        'fecha_inicio',
        'fecha_nueva',
        'tipo',
        'observaciones',
        'documento_path',
        'documento_nombre',
    ];

    protected $casts = [
        'fecha_anterior' => 'date:Y-m-d',
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_nueva' => 'date:Y-m-d',
    ];

    protected static function booted(): void
    {
        static::creating(function (ContratoProrroga $prorroga): void {
            if (! $prorroga->contrato_id) {
                throw ValidationException::withMessages([
                    'contrato_id' => 'Toda prórroga debe pertenecer a un contrato registrado.',
                ]);
            }
        });

        static::created(function (ContratoProrroga $prorroga): void {
            if ($prorroga->tipo === 'prorroga' && $prorroga->fecha_nueva) {
                Preaviso::firstOrCreate(
                    ['prorroga_id' => $prorroga->id],
                    [
                        'colaborador_id' => $prorroga->colaborador_id,
                        'contrato_id'    => $prorroga->contrato_id,
                        'fecha'          => $prorroga->fecha_nueva,
                        'fecha_desde'    => $prorroga->fechaInicioEfectiva(),
                        'fecha_hasta'    => $prorroga->fecha_nueva,
                    ]
                );
            }
        });

        static::updated(function (ContratoProrroga $prorroga): void {
            if ($prorroga->wasChanged(['fecha_nueva', 'fecha_inicio', 'fecha_anterior']) && $prorroga->fecha_nueva) {
                if ($preaviso = $prorroga->preaviso) {
                    $preaviso->update([
                        'fecha'       => $prorroga->fecha_nueva,
                        'fecha_desde' => $prorroga->fechaInicioEfectiva(),
                        'fecha_hasta' => $prorroga->fecha_nueva,
                    ]);
                }
            }
        });

        static::deleting(function (ContratoProrroga $prorroga): void {
            if (! $prorroga->isForceDeleting()) {
                $prorroga->preaviso?->delete();
                if ($prorroga->fecha_nueva) {
                    ColaboradorDocumento::query()
                        ->where('colaborador_id', $prorroga->colaborador_id)
                        ->where('contrato_id', $prorroga->contrato_id)
                        ->where('campo', 'documento_preaviso_terminacion')
                        ->whereDate('fecha_documento', $prorroga->fecha_nueva)
                        ->get()
                        ->each
                        ->delete();
                }

                return;
            }

            if ($prorroga->documento_path && Storage::disk('private')->exists($prorroga->documento_path)) {
                Storage::disk('private')->delete($prorroga->documento_path);
            }

            $prorroga->preaviso()->withTrashed()->first()?->forceDelete();
            if ($prorroga->fecha_nueva) {
                $docPreaviso = ColaboradorDocumento::withTrashed()
                    ->where('colaborador_id', $prorroga->colaborador_id)
                    ->where('contrato_id', $prorroga->contrato_id)
                    ->where('campo', 'documento_preaviso_terminacion')
                    ->whereDate('fecha_documento', $prorroga->fecha_nueva)
                    ->first();

                if ($docPreaviso) {
                    if ($docPreaviso->path && Storage::disk('private')->exists($docPreaviso->path)) {
                        Storage::disk('private')->delete($docPreaviso->path);
                    }
                    $docPreaviso->forceDelete();
                }
            }
        });
    }

    public function fechaInicioEfectiva(): ?Carbon
    {
        if ($this->tipo !== 'prorroga') {
            return null;
        }

        return $this->fecha_inicio ?? $this->fecha_anterior?->copy()->addDay();
    }

    public static function esProrrogaAnual(int $numero): bool
    {
        return $numero > self::MAX_PRORROGAS_INICIALES;
    }

    public static function fechaFinAnual(Carbon $fechaInicio): Carbon
    {
        return $fechaInicio->copy()->addYearNoOverflow()->subDay();
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(ColaboradorContrato::class, 'contrato_id');
    }

    public function preaviso(): HasOne
    {
        return $this->hasOne(Preaviso::class, 'prorroga_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
