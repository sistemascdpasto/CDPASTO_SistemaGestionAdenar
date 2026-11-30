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

        return $cargosGeovictoria
            ->merge($cargosAsignados)
            ->map(fn (string $cargo) => mb_strtoupper(trim($cargo), 'UTF-8'))
            ->unique()
            ->sort()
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
                mb_strtoupper(trim($cargo), 'UTF-8') => $area,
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
        foreach (collect($nombres)->map(fn ($cargo) => mb_strtoupper(trim((string) $cargo), 'UTF-8'))->filter()->unique() as $nombre) {
            Cargo::firstOrCreate(['nombre' => $nombre]);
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
        return collect(config('gente.colaboradores.tipos_contrato', []))
            ->merge(OpcionCatalogo::opcionesDe('tipo_contrato'))
            ->merge(
                Colaborador::query()
                    ->whereNotNull('tipo_contrato')
                    ->where('tipo_contrato', '!=', '')
                    ->distinct()
                    ->pluck('tipo_contrato'),
            )
            ->unique()
            ->sort()
            ->values()
            ->all();
    }
}
