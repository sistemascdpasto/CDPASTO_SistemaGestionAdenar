<?php

namespace App\Services\Reparto;

use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\ModulacionNovedad;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ModulacionPlaneacionService
{
    public function __construct(
        private readonly ModulacionUbicacionesService $ubicaciones,
        private readonly ModulacionTripulacionService $tripulacion,
    ) {
    }

    public function validar(array $validated, string $centro): ?string
    {
        return $this->validarCentroPlaneacion($validated, $centro)
            ?? $this->validarTraslado($validated, $centro)
            ?? $this->validarPlacasDelCentro($validated, $centro)
            ?? $this->validarRutasProtegidas($validated)
            ?? $this->validarTripulacionUnica($validated);
    }

    private function validarRutasProtegidas(array $validated): ?string
    {
        if (!filled($validated['modulacion_id'] ?? null)) {
            return null;
        }

        $modulacion = Modulacion::find($validated['modulacion_id']);
        if (!$modulacion) {
            return null;
        }

        $itemsExistentes = $modulacion->items()->get(['id', 'placa'])->keyBy('id');
        $itemsPorPlaca = $itemsExistentes->keyBy(fn ($item) => $this->normalizarPlaca($item->placa));
        $idsExistentes = $itemsExistentes->keys();
        $idsEnviados = collect();

        foreach ($validated['rutas'] ?? [] as $ruta) {
            if (filled($ruta['id'] ?? null)) {
                $itemId = (int) $ruta['id'];
                if (!$itemsExistentes->has($itemId)) {
                    return 'Una o más rutas no pertenecen a la planeación seleccionada.';
                }

                $idsEnviados->push($itemId);
                continue;
            }

            $item = $itemsPorPlaca->get($this->normalizarPlaca($ruta['placa'] ?? ''));
            if ($item) {
                $idsEnviados->push($item->id);
            }
        }

        $idsEnviados = $idsEnviados->unique();
        $idsEliminados = $idsExistentes->diff($idsEnviados);
        if ($idsEliminados->isNotEmpty()
            && VehiculoInspeccion5s::whereIn('modulacion_item_id', $idsEliminados)->exists()) {
            return 'No se puede eliminar una ruta que tiene una inspección 5S asociada.';
        }

        return null;
    }

    private function validarTraslado(array $validated, string $centro): ?string
    {
        if (!filled($validated['modulacion_id'] ?? null)) {
            return null;
        }

        $modulacion = Modulacion::find($validated['modulacion_id']);
        if (!$modulacion || substr((string) $modulacion->fecha, 0, 10) === $validated['fecha']) {
            return null;
        }

        if (($validated['modo'] ?? null) === 'crear') {
            return 'En modo creación no se puede trasladar una planeación existente a otra fecha.';
        }

        $destinoExiste = Modulacion::whereDate('fecha', $validated['fecha'])
            ->where('centro', $centro)
            ->where('id', '!=', $modulacion->id)
            ->exists();

        if ($destinoExiste && !in_array($validated['traslado_conflicto'] ?? null, ['mezclar', 'reemplazar', 'seleccionar'], true)) {
            return 'La fecha destino ya tiene una planeación. Seleccione cómo resolver el conflicto antes de guardar.';
        }

        return null;
    }

    private function validarCentroPlaneacion(array $validated, string $centro): ?string
    {
        $existente = filled($validated['modulacion_id'] ?? null)
            ? Modulacion::select('centro')->find($validated['modulacion_id'])
            : null;

        if ($existente?->centro && $existente->centro !== $centro) {
            return "La planeación seleccionada pertenece al centro {$existente->centro}"
                . " y no puede modificarse desde el centro {$centro}.";
        }

        return null;
    }

    private function validarPlacasDelCentro(array $validated, string $centro): ?string
    {
        $placasEnviadas = collect($validated['rutas'] ?? [])
            ->flatMap(fn (array $ruta) => [$ruta['placa'] ?? null, $ruta['placa_adicional'] ?? null])
            ->map(fn ($placa) => strtoupper(trim((string) $placa)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $placasAjenas = Vehiculo::whereIn('placa', $placasEnviadas)
            ->whereNotNull('centro')
            ->where('centro', '!=', $centro)
            ->pluck('placa');

        return $placasAjenas->isEmpty()
            ? null
            : "Las siguientes placas no pertenecen al centro {$centro} y no pueden incluirse: "
                . $placasAjenas->implode(', ') . '.';
    }

    private function validarTripulacionUnica(array $validated): ?string
    {
        [$fijosIds, $fijosCedulas] = $this->obtenerFijos($validated);
        $fecha = $validated['fecha'] ?? '';
        $asignadosIds = [];
        $asignadosCedulas = [];

        foreach ($this->obtenerTripulacion($validated) as $miembro) {
            ['colaboradorId' => $colaboradorId, 'cedula' => $cedula, 'nombre' => $nombre] = $miembro;

            $error = $this->mensajeSiDuplicado(
                $colaboradorId,
                $asignadosIds,
                $fijosIds,
                "El colaborador '{$nombre}' ya se encuentra programado en otra ruta para la fecha {$fecha}.",
            ) ?? $this->mensajeSiDuplicado(
                $cedula,
                $asignadosCedulas,
                $fijosCedulas,
                "El colaborador con cédula '{$cedula}' ({$nombre}) ya se encuentra programado en otra ruta para la fecha {$fecha}.",
            );

            if ($error) {
                return $error;
            }

            $asignadosIds += $colaboradorId ? [$colaboradorId => true] : [];
            $asignadosCedulas += $cedula ? [$cedula => true] : [];
        }

        return null;
    }

    private function obtenerTripulacion(array $validated): Collection
    {
        return collect($validated['rutas'] ?? [])
            ->flatMap(fn (array $ruta) => $ruta['tripulacion'] ?? [])
            ->map(fn (array $miembro) => [
                'colaboradorId' => ((string) ($miembro['colaborador_id'] ?? '')) ?: null,
                'cedula' => trim((string) ($miembro['cedula'] ?? '')) ?: null,
                'nombre' => $miembro['nombres'] ?? 'Colaborador',
            ]);
    }

    private function mensajeSiDuplicado(
        ?string $valor,
        array $asignados,
        array $fijos,
        string $mensaje,
    ): ?string {
        $estaDuplicado = $valor !== null
            && isset($asignados[$valor])
            && !in_array($valor, $fijos, true);

        return $estaDuplicado ? $mensaje : null;
    }

    private function obtenerFijos(array $validated): array
    {
        $enviados = collect($validated['novedades'] ?? [])
            ->filter(fn (array $novedad) => !empty($novedad['fijo']));

        $guardados = filled($validated['modulacion_id'] ?? null)
            ? ModulacionNovedad::where('modulacion_id', $validated['modulacion_id'])
                ->where('fijo', true)
                ->get(['colaborador_id', 'cedula'])
                ->map->toArray()
            : collect();

        $fijos = $enviados->concat($guardados);

        $fijosIds = $fijos->pluck('colaborador_id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();

        $fijosCedulas = $fijos->pluck('cedula')
            ->filter()
            ->map(fn ($cedula) => trim((string) $cedula))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [$fijosIds, $fijosCedulas];
    }

    public function guardar(array $validated, string $centro, ?int $userId): Modulacion
    {
        $this->ubicaciones->guardarUbicacionesDeRutas($validated['rutas']);

        return DB::transaction(function () use ($validated, $centro, $userId): Modulacion {
            $fechaAnterior = filled($validated['modulacion_id'] ?? null)
                ? Modulacion::whereKey($validated['modulacion_id'])->value('fecha')
                : null;
            $esTraslado = $fechaAnterior !== null
                && substr((string) $fechaAnterior, 0, 10) !== $validated['fecha'];

            $modulacion = $this->obtenerModulacion($validated, $centro, $userId);
            $validated['rutas'] = $this->tripulacion->preservarCargosGuardados($validated['rutas'], $modulacion);

            $this->guardarItems($modulacion, $validated['rutas']);
            $this->guardarNovedades($modulacion, $validated['novedades'] ?? [], $esTraslado);

            return $modulacion;
        });
    }

    private function obtenerModulacion(array $validated, string $centro, ?int $userId): Modulacion
    {
        if (filled($validated['modulacion_id'] ?? null)) {
            $modulacion = Modulacion::findOrFail($validated['modulacion_id']);
            if (substr((string) $modulacion->fecha, 0, 10) !== $validated['fecha']) {
                $modulacion = $this->liberarFechaDestino($modulacion, $validated['fecha'], $centro, $validated);
            }
        } else {
            $modulacion = Modulacion::firstOrCreate(
                ['fecha' => $validated['fecha'], 'centro' => $centro],
                $this->datosDespacho($validated) + ['user_id' => $userId],
            );
        }

        $modulacion->update(
            ['fecha' => $validated['fecha'], 'centro' => $centro]
            + $this->datosDespacho($validated, $modulacion),
        );

        return $modulacion;
    }

    private function liberarFechaDestino(Modulacion $modulacion, string $fecha, string $centro, array $validated): Modulacion
    {
        $destinoExistente = Modulacion::whereDate('fecha', $fecha)
            ->where('centro', $centro)
            ->where('id', '!=', $modulacion->id)
            ->first();

        if ($destinoExistente && !in_array($validated['traslado_conflicto'] ?? null, ['mezclar', 'reemplazar', 'seleccionar'], true)) {
            throw ValidationException::withMessages([
                'fecha' => 'La fecha destino ya tiene una planeación. Seleccione cómo resolver el conflicto.',
            ]);
        }

        $destinoExistente?->items()->delete();
        $destinoExistente?->novedades()->delete();
        $destinoExistente?->forceDelete();

        return $modulacion;
    }

    private function datosDespacho(array $validated, ?Modulacion $modulacion = null): array
    {
        return collect(['ud_programado_por', 'despachado_por_colaborador_id', 'despachado_por_nombre'])
            ->mapWithKeys(fn (string $campo) => [$campo => $validated[$campo] ?? $modulacion?->{$campo}])
            ->all();
    }

    private function guardarItems(Modulacion $modulacion, array $rutas): void
    {
        $itemsExistentes = $modulacion->items()->get()->keyBy('id');
        $itemsPorPlaca = $itemsExistentes->keyBy(fn ($item) => $this->normalizarPlaca($item->placa));
        $idsConservados = [];

        foreach ($rutas as $ruta) {
            $datos = $this->construirItem($ruta);
            $itemId = $ruta['id'] ?? null;
            $item = $itemId !== null
                ? $itemsExistentes->get((int) $itemId)
                : $itemsPorPlaca->get($this->normalizarPlaca($ruta['placa']));

            if ($item) {
                $item->update($datos);
                $this->sincronizarVehiculoInspeccion($item, $modulacion->centro);
            } else {
                $item = $modulacion->items()->create($datos);
            }

            $idsConservados[] = $item->id;
        }

        $modulacion->items()->whereNotIn('id', $idsConservados)->delete();
    }

    private function sincronizarVehiculoInspeccion(ModulacionItem $item, string $centro): void
    {
        VehiculoInspeccion5s::query()
            ->where('modulacion_item_id', $item->id)
            ->update([
                'vehiculo_id' => Vehiculo::query()
                    ->where('placa', $item->placa)
                    ->value('id'),
                'centro' => $centro,
            ]);
    }

    private function normalizarPlaca(mixed $placa): string
    {
        return strtoupper(trim((string) $placa));
    }

    private function construirItem(array $ruta): array
    {
        $tripulacion = array_map(
            fn ($miembro) => $this->normalizarCargo($miembro),
            $ruta['tripulacion'] ?? [],
        );
        $primerMiembro = $tripulacion[0] ?? null;

        $cargoRuta = is_array($primerMiembro) && array_key_exists('cargo', $primerMiembro)
            ? $primerMiembro['cargo']
            : $this->enMayusculas($ruta['cargo'] ?? null);

        return [
            'placa' => $ruta['placa'],
            'placa_adicional' => filled($ruta['placa_adicional'] ?? null)
                ? strtoupper(trim((string) $ruta['placa_adicional']))
                : null,
            'doc_tras' => $ruta['doc_tras'] ?? null,
            'ud' => $ruta['ud'] ?? null,
            'cargo' => $cargoRuta,
            'colaborador_id' => $primerMiembro['colaborador_id'] ?? null,
            'cedula' => $primerMiembro['cedula'] ?? null,
            'nombres' => $primerMiembro['nombres'] ?? null,
            'reunion' => $ruta['reunion'] ?? null,
            'tripulacion' => $tripulacion,
            'viajes' => $ruta['viajes'] ?? [],
        ];
    }

    private function normalizarCargo(mixed $miembro): mixed
    {
        return is_array($miembro) && isset($miembro['cargo'])
            ? array_merge($miembro, ['cargo' => $this->enMayusculas($miembro['cargo'])])
            : $miembro;
    }

    private function enMayusculas(mixed $valor): ?string
    {
        return $valor === null ? null : mb_strtoupper(trim((string) $valor), 'UTF-8');
    }

    private function guardarNovedades(Modulacion $modulacion, array $novedades, bool $reemplazar): void
    {
        if ($reemplazar) {
            $modulacion->novedades()->delete();
        }

        collect($novedades)->each(function (array $novedad, int $index) use ($modulacion) {
            $colaboradorId = $novedad['colaborador_id'] ?? null;
            $cedula = filled($novedad['cedula'] ?? null)
                ? trim((string) $novedad['cedula'])
                : null;

            if (!$colaboradorId && !$cedula) {
                return;
            }

            $novedadExistente = ModulacionNovedad::where('modulacion_id', $modulacion->id)
                ->where(function ($query) use ($colaboradorId, $cedula) {
                    if ($colaboradorId) {
                        $query->where('colaborador_id', $colaboradorId);
                    } elseif ($cedula) {
                        $query->where('cedula', $cedula);
                    }
                })
                ->first();

            $datos = [
                'modulacion_id' => $modulacion->id,
                'colaborador_id' => $colaboradorId ?: null,
                'cedula' => $cedula,
                'nombres' => $novedad['nombres'] ?? null,
                'cargo' => $novedad['cargo'] ?? null,
                'fijo' => !empty($novedad['fijo']),
                'rescate' => !empty($novedad['rescate']),
                'orden' => $novedad['orden'] ?? $index,
                'permiso' => !empty($novedad['permiso']),
                'no_asitio' => !empty($novedad['no_asitio']),
                'incapacidad' => !empty($novedad['incapacidad']),
                'vacaciones' => !empty($novedad['vacaciones']),
                'observaciones' => $novedad['observaciones'] ?? null,
            ];

            if ($novedadExistente) {
                $novedadExistente->update($datos);
            } else {
                ModulacionNovedad::create($datos);
            }
        });
    }
}
