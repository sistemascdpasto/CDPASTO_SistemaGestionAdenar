<?php

namespace App\Services\Seguridad;

use App\Models\Gente\Cargo;
use App\Models\Gente\OpcionCatalogo;
use App\Models\Gente\PerfilCargo;
use App\Models\GeovictoriaAsistencia;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;

class ColaboradorCatalogoService
{
    /**
     * @return array<int, string>
     */
    public function cargos(): array
    {
        $cargosGeovictoria = GeovictoriaAsistencia::query()
            ->whereNotNull('cargo')
            ->where('cargo', '!=', '')
            ->distinct()
            ->pluck('cargo')
            ->map(fn (string $cargo) => mb_strtoupper(trim($cargo), 'UTF-8'))
            ->filter()
            ->unique()
            ->values();

        $cargosAsignados = ColaboradorCargo::query()
            ->whereNotNull('cargo')
            ->where('cargo', '!=', '')
            ->distinct()
            ->pluck('cargo')
            ->merge(
                Colaborador::query()
                    ->whereNotNull('cargo')
                    ->where('cargo', '!=', '')
                    ->distinct()
                    ->pluck('cargo'),
            )
            ->map(fn (string $cargo) => mb_strtoupper(trim($cargo), 'UTF-8'))
            ->filter()
            ->unique()
            ->values();

        $this->sincronizarCargosCatalogo($cargosGeovictoria->merge($cargosAsignados));

        return Cargo::query()
            ->orderBy('nombre')
            ->pluck('nombre')
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function areasPorCargo(): array
    {
        return Cargo::query()
            ->whereNotNull('area')
            ->where('area', '!=', '')
            ->pluck('area', 'nombre')
            ->mapWithKeys(fn (string $area, string $cargo) => [
                mb_strtoupper(trim($cargo), 'UTF-8') => OpcionCatalogo::normalizarArea($area) ?? '',
            ])
            ->all();
    }

    /**
     * Adds observed cargo names to the catalog without replacing profiles
     * already maintained in the application.
     *
     * @param  iterable<mixed>  $nombres
     */
    public function sincronizarCargosCatalogo(iterable $nombres): void
    {
        foreach (collect($nombres)->map(fn ($cargo) => Cargo::nombreCanonico((string) $cargo))->filter()->unique() as $nombre) {
            if (! Cargo::withTrashed()->where('nombre', $nombre)->exists()) {
                Cargo::create(['nombre' => $nombre]);
            }
        }
    }

    /**
     * Devuelve las observaciones indexadas por el nombre del perfil.
     *
     * @return array<string, string>
     */
    public function perfilesCargos(): array
    {
        $perfilesLegados = Cargo::query()
            ->whereNotNull('perfil')
            ->where('perfil', '!=', '')
            ->pluck('perfil', 'nombre')
            ->all();

        $perfiles = PerfilCargo::query()
            ->orderBy('nombre')
            ->pluck('observaciones', 'nombre')
            ->all();

        return array_merge($perfilesLegados, $perfiles);
    }

    /**
     * @return array<int, string>
     */
    public function tiposContrato(): array
    {
        return OpcionCatalogo::opcionesDe('tipo_contrato');
    }
}
