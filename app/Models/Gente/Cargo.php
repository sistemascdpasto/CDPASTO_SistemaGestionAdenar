<?php

namespace App\Models\Gente;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Cargo extends Model
{
    use SoftDeletes;

    protected $table = 'cargos';

    protected $fillable = [
        'nombre',
        'nombre_sustituto',
        'area',
        'perfil',
        'valor_cvd',
    ];

    protected $casts = [
        'valor_cvd' => 'integer',
    ];

    /** El nombre del cargo siempre se guarda en MAYÚSCULAS. */
    protected function setNombreAttribute(string $value): void
    {
        $this->attributes['nombre'] = mb_strtoupper(trim($value), 'UTF-8');
    }

    protected function setNombreSustitutoAttribute(?string $value): void
    {
        $this->attributes['nombre_sustituto'] = $value !== null
            ? mb_strtoupper(trim($value), 'UTF-8')
            : null;
    }

    protected function setAreaAttribute(?string $value): void
    {
        $this->attributes['area'] = OpcionCatalogo::normalizarArea($value);
    }

    public static function nombreCanonico(?string $nombre): ?string
    {
        $nombre = mb_strtoupper(trim((string) $nombre), 'UTF-8');

        if ($nombre === '') {
            return null;
        }

        $vistos = [];

        while (! isset($vistos[$nombre])) {
            $vistos[$nombre] = true;
            $cargo = static::withTrashed()->where('nombre', $nombre)->first();

            if (! $cargo) {
                return $nombre;
            }

            if (! $cargo->trashed()) {
                return $cargo->nombre;
            }

            if (! $cargo->nombre_sustituto) {
                return null;
            }

            $nombre = mb_strtoupper(trim($cargo->nombre_sustituto), 'UTF-8');
        }

        return null;
    }
}
