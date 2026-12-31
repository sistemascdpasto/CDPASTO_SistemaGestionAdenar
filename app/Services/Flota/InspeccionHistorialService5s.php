<?php

namespace App\Services\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sAsignacion;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Support\Collection;

class InspeccionHistorialService5s
{
    public function filas(
        array $filtros,
        bool $esGestion,
        array $idsPendientesRescate,
        ?Colaborador $colaboradorRescate,
        string $hoy,
        InspeccionService5s $inspeccionService
    ): array {
        $inspecciones = $this->consultarInspecciones($filtros, $esGestion, $idsPendientesRescate);
        $idsConductoresPorItem = $inspeccionService->idsConductoresPlanificadosPorItems(
            $inspecciones->pluck('modulacionItem')->filter()->unique('id')->values()
        );
        $colaboradoresPlanificados = $this->colaboradoresPorIds(
            collect($idsConductoresPorItem)->flatten()->unique()->values()
        );

        $realizadas = $this->mapearInspecciones(
            $inspecciones,
            $idsConductoresPorItem,
            $colaboradoresPlanificados,
            $esGestion,
            $colaboradorRescate,
            $hoy
        );

        $pendientesItems = $this->consultarPendientes($filtros, $esGestion, $idsPendientesRescate);
        $idsConductoresPendientesPorItem = $inspeccionService->idsConductoresPlanificadosPorItems($pendientesItems);
        $colaboradoresPendientes = $this->colaboradoresPorIds(
            collect($idsConductoresPendientesPorItem)->flatten()->unique()->values()
        );
        $pendientes = $this->mapearPendientes(
            $pendientesItems,
            $idsConductoresPendientesPorItem,
            $colaboradoresPendientes,
            (string) $filtros['fecha_desde']
        );

        $filas = $this->aplicarFiltrosDeConductorYEstado(
            $realizadas->concat($pendientes),
            (string) $filtros['estado'],
            (string) $filtros['colaborador']
        );

        return [
            'filas' => $this->ordenar($filas)->values(),
            'realizadas' => $realizadas->sum(
                fn (array $fila): int => collect($fila['conductores'])->where('estado', 'realizada')->count()
            ),
            'faltantes' => $realizadas->sum(
                fn (array $fila): int => collect($fila['conductores'])->where('estado', 'pendiente')->count()
            ) + $pendientes->sum(fn (array $fila): int => count($fila['conductores'])),
        ];
    }

    private function consultarInspecciones(
        array $filtros,
        bool $esGestion,
        array $idsPendientesRescate
    ): Collection {
        return VehiculoInspeccion5s::query()
            ->where('fecha', '>=', $filtros['fecha_desde'])
            ->where('fecha', '<=', $filtros['fecha_hasta'])
            ->when(
                ! $esGestion,
                fn ($query) => $query->whereIn('modulacion_item_id', $idsPendientesRescate)
            )
            ->when(
                $filtros['placa'] !== '',
                fn ($query) => $query->whereHas(
                    'vehiculo',
                    fn ($queryVehiculo) => $queryVehiculo
                        ->withTrashed()
                        ->where('placa', 'like', "%{$filtros['placa']}%")
                )
            )
            ->when(
                in_array($filtros['centro'], ['UC', 'UD'], true),
                fn ($query) => $query->where('centro', $filtros['centro'])
            )
            ->when(
                $filtros['colaborador'] !== '',
                fn ($query) => $query->where(
                    fn ($subquery) => $subquery
                        ->whereHas(
                            'colaborador',
                            fn ($queryColaborador) => $queryColaborador
                                ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$filtros['colaborador']}%"])
                                ->orWhere('cedula', 'like', "%{$filtros['colaborador']}%")
                        )
                        ->orWhereHas(
                            'tripulantes.colaborador',
                            fn ($queryColaborador) => $queryColaborador
                                ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$filtros['colaborador']}%"])
                                ->orWhere('cedula', 'like', "%{$filtros['colaborador']}%")
                        )
                        ->orWhereHas(
                            'asignaciones.colaborador',
                            fn ($queryColaborador) => $queryColaborador
                                ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$filtros['colaborador']}%"])
                                ->orWhere('cedula', 'like', "%{$filtros['colaborador']}%")
                        )
                )
            )
            ->with([
                'respuestas.criterio',
                'usuarioFlota',
                'vehiculo',
                'modulacionItem',
                'colaborador.user',
                'tripulantes.colaborador',
                'asignaciones.colaborador',
                'asignaciones.evaluacion.respuestas.criterio',
                'asignaciones.evaluacion.evidencias',
                'asignaciones.evaluacion.usuarioFlota',
                'asignaciones.evaluacion.realizadoPor',
                'evidenciasRelativas',
            ])
            ->orderByDesc('fecha')
            ->orderBy(
                Vehiculo::withTrashed()
                    ->select('placa')
                    ->whereColumn('vehiculos.id', 'vehiculo_inspecciones_5s.vehiculo_id')
            )
            ->get();
    }

    private function consultarPendientes(
        array $filtros,
        bool $esGestion,
        array $idsPendientesRescate
    ): Collection {
        return ModulacionItem::query()
            ->with('modulacion')
            ->whereNotNull('doc_tras')
            ->whereRaw("TRIM(doc_tras) <> ''")
            ->when(
                ! $esGestion,
                fn ($query) => $query
                    ->whereNotExists(fn ($subquery) => $subquery
                        ->selectRaw('1')
                        ->from('vehiculo_inspecciones_5s as inspecciones_rescate')
                        ->whereColumn('inspecciones_rescate.modulacion_item_id', 'modulacion_items.id'))
                    ->whereIn('id', $idsPendientesRescate)
            )
            ->whereHas(
                'modulacion',
                fn ($query) => $query
                    ->where('fecha', '>=', $filtros['fecha_desde'])
                    ->where('fecha', '<=', $filtros['fecha_hasta'])
                    ->when(
                        in_array($filtros['centro'], ['UC', 'UD'], true),
                        fn ($queryCentro) => $queryCentro->where('centro', $filtros['centro'])
                    )
            )
            ->when(
                $filtros['placa'] !== '',
                fn ($query) => $query->where('placa', 'like', "%{$filtros['placa']}%")
            )
            ->when(
                $filtros['colaborador'] !== '',
                fn ($query) => $query->where(
                    fn ($subquery) => $subquery
                        ->where('nombres', 'like', "%{$filtros['colaborador']}%")
                        ->orWhere('cedula', 'like', "%{$filtros['colaborador']}%")
                        ->orWhere('tripulacion', 'like', "%{$filtros['colaborador']}%")
                        ->orWhereExists(function ($queryTripulante) use ($filtros): void {
                            $queryTripulante
                                ->selectRaw('1')
                                ->from('vehiculo_inspeccion_5s_tripulantes as tripulantes')
                                ->join(
                                    'vehiculo_inspecciones_5s as inspecciones',
                                    'inspecciones.id',
                                    '=',
                                    'tripulantes.inspeccion_id'
                                )
                                ->join(
                                    'colaboradores as tripulante_colaborador',
                                    'tripulante_colaborador.id',
                                    '=',
                                    'tripulantes.colaborador_id'
                                )
                                ->whereColumn('inspecciones.modulacion_item_id', 'modulacion_items.id')
                                ->where(function ($queryNombre) use ($filtros): void {
                                    $queryNombre
                                        ->whereRaw(
                                            "CONCAT(tripulante_colaborador.nombres, ' ', tripulante_colaborador.apellidos) LIKE ?",
                                            ["%{$filtros['colaborador']}%"]
                                        )
                                        ->orWhere('tripulante_colaborador.cedula', 'like', "%{$filtros['colaborador']}%");
                                });
                        })
                )
            )
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('vehiculo_inspecciones_5s as inspecciones')
                ->whereColumn('inspecciones.modulacion_item_id', 'modulacion_items.id'))
            ->get()
            ->sortByDesc(fn (ModulacionItem $item): string => (string) $item->modulacion?->fecha)
            ->sortBy('placa')
            ->values();
    }

    private function mapearPendientes(
        Collection $items,
        array $idsConductoresPorItem,
        Collection $colaboradores,
        string $fechaDesde
    ): Collection {
        return $items->map(function (ModulacionItem $item) use (
            $idsConductoresPorItem,
            $colaboradores,
            $fechaDesde
        ): array {
            $conductores = collect($idsConductoresPorItem[$item->id] ?? [])
                ->map(fn (int $id) => $colaboradores->get($id))
                ->filter()
                ->map(fn (Colaborador $conductor): array => [
                    'nombre' => $conductor->nombre_completo,
                    'colaborador_id' => $conductor->id,
                    'cedula' => $conductor->cedula,
                    'asignacion_id' => null,
                    'tiene_evaluacion' => false,
                    'diligenciada_por' => null,
                    'tipo' => 'original',
                    'estado' => 'pendiente',
                    'tiene_evidencia' => false,
                    'reemplazado_por' => null,
                    'puntaje' => null,
                    'porcentaje' => null,
                    'responsable_actual' => true,
                ])
                ->values();
            $fechaModulacion = $item->modulacion?->fecha;
            $fechaFila = is_string($fechaModulacion)
                ? substr($fechaModulacion, 0, 10)
                : ($fechaModulacion?->format('Y-m-d') ?? $fechaDesde);

            return [
                'id' => null,
                'modulacion_item_id' => $item->id,
                'placa' => strtoupper(trim($item->placa)),
                'fecha' => $fechaFila,
                'centro' => $item->modulacion?->centro ?? '',
                'colaborador_nombres' => $conductores->first()['nombre'] ?? trim((string) ($item->nombres ?? '')),
                'diligenciada_por' => null,
                'conductor_realizo' => null,
                'conductor_pendiente' => $conductores->pluck('nombre')->all(),
                'conductores' => $conductores->all(),
                'puntaje' => null,
                'porcentaje' => null,
                'estado' => 'pendiente',
            ];
        });
    }

    private function colaboradoresPorIds(Collection $ids): Collection
    {
        return $ids->isEmpty()
            ? collect()
            : Colaborador::query()->whereIn('id', $ids->all())->get()->keyBy('id');
    }

    private function aplicarFiltrosDeConductorYEstado(
        Collection $filas,
        string $estado,
        string $colaborador
    ): Collection {
        $busqueda = mb_strtolower($colaborador, 'UTF-8');

        return $filas->flatMap(function (array $fila) use ($estado, $busqueda): array {
            $conductores = collect($fila['conductores'] ?? []);
            if ($conductores->isEmpty()) {
                $estadoConductor = $estado === 'realizadas' ? 'realizada' : 'pendiente';

                return match (true) {
                    $estado === 'todos', $fila['estado'] === $estadoConductor => [$fila],
                    default => [],
                };
            }

            $conductores = $busqueda === ''
                ? $conductores
                : $conductores->filter(function (array $conductor) use ($busqueda): bool {
                    $nombre = mb_strtolower((string) ($conductor['nombre'] ?? ''), 'UTF-8');
                    $cedula = mb_strtolower((string) ($conductor['cedula'] ?? ''), 'UTF-8');

                    return str_contains($nombre, $busqueda) || str_contains($cedula, $busqueda);
                });

            $estadoConductor = $estado === 'realizadas' ? 'realizada' : 'pendiente';
            $conductoresFiltrados = $estado === 'todos'
                ? $conductores
                : $conductores->where('estado', $estadoConductor);

            return $conductoresFiltrados
                ->map(fn (array $conductor): array => [
                    ...$fila,
                    'conductores' => [$conductor],
                    'estado' => $conductor['estado'] ?? $fila['estado'],
                ])
                ->values()
                ->all();
        });
    }

    private function ordenar(Collection $filas): Collection
    {
        return $filas->sort(function (array $a, array $b): int {
            $porFecha = strcmp($b['fecha'], $a['fecha']);
            if ($porFecha !== 0) {
                return $porFecha;
            }

            $porPlaca = strcmp($a['placa'], $b['placa']);
            if ($porPlaca !== 0) {
                return $porPlaca;
            }

            $ordenEstado = ['realizada' => 0, 'no_aplica' => 1, 'pendiente' => 2];

            return ($ordenEstado[$a['estado']] ?? 3) <=> ($ordenEstado[$b['estado']] ?? 3);
        });
    }

    /**
     * @param Collection<int, VehiculoInspeccion5s> $inspecciones
     * @param array<int, array<int>> $idsConductoresPorItem
     * @param Collection<int, Colaborador> $colaboradoresPlanificados
     * @return Collection<int, array<string, mixed>>
     */
    public function mapearInspecciones(
        Collection $inspecciones,
        array $idsConductoresPorItem,
        Collection $colaboradoresPlanificados,
        bool $esGestion,
        ?Colaborador $colaboradorRescate,
        string $hoy
    ): Collection {
        return $inspecciones->map(function (VehiculoInspeccion5s $inspeccion) use (
            $idsConductoresPorItem,
            $colaboradoresPlanificados,
            $esGestion,
            $colaboradorRescate,
            $hoy
        ): array {
            $asignaciones = $inspeccion->asignaciones;
            $asignacionActual = $asignaciones
                ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion): bool =>
                    $asignacion->reemplazado_en === null
                    && $asignacion->evaluacion?->estado !== 'no_aplica')
                ->last();

            $conductores = $asignaciones
                ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion): bool =>
                    $asignacion->evaluacion !== null || $asignacion->reemplazado_en === null)
                ->map(fn (VehiculoInspeccion5sAsignacion $asignacion): array =>
                    $this->mapearConductor($asignacion, $asignacionActual))
                ->values();

            $evaluacionActual = $asignacionActual?->evaluacion;
            $realizada = $evaluacionActual?->estado === 'realizada'
                && $evaluacionActual->evidencias->isNotEmpty();
            if ($asignaciones->isEmpty()) {
                $realizada = $inspeccion->evidenciasRelativas->isNotEmpty();
            }

            $evaluacionRealizada = $asignaciones->first(
                fn (VehiculoInspeccion5sAsignacion $asignacion): bool =>
                    $asignacion->evaluacion?->estado === 'realizada'
                    && $asignacion->evaluacion->evidencias->isNotEmpty()
            );
            $respuestasActuales = $evaluacionRealizada?->evaluacion?->respuestas
                ?? $evaluacionActual?->respuestas
                ?? $inspeccion->respuestas;
            $puntaje = $respuestasActuales->filter(fn ($respuesta): bool => (bool) $respuesta->resultado)->count();
            $idsPlanificados = $idsConductoresPorItem[$inspeccion->modulacion_item_id] ?? [];
            $colaboradorLegadoId = (int) ($inspeccion->colaborador_id ?? 0);

            if ($conductores->isEmpty()
                && ($idsPlanificados === [] || in_array($colaboradorLegadoId, $idsPlanificados, true))) {
                $conductores = collect([[
                    'nombre' => $inspeccion->colaborador_nombres,
                    'colaborador_id' => $inspeccion->colaborador_id,
                    'cedula' => $inspeccion->colaborador?->cedula,
                    'asignacion_id' => null,
                    'tiene_evaluacion' => false,
                    'diligenciada_por' => $realizada
                        ? ($inspeccion->usuarioFlota?->name ?? $inspeccion->colaborador_nombres)
                        : null,
                    'tipo' => 'original',
                    'estado' => $realizada ? 'realizada' : 'pendiente',
                    'tiene_evidencia' => $inspeccion->evidenciasRelativas->isNotEmpty(),
                    'reemplazado_por' => null,
                    'puntaje' => $respuestasActuales->isNotEmpty() ? $puntaje : null,
                    'porcentaje' => $respuestasActuales->isNotEmpty() ? (int) round(($puntaje / 11) * 100) : null,
                    'responsable_actual' => true,
                ]]);
            }

            $idsAsignados = $asignaciones
                ->pluck('colaborador_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            if ($asignaciones->isEmpty() && in_array($colaboradorLegadoId, $idsPlanificados, true)) {
                $idsAsignados[] = $colaboradorLegadoId;
            }

            foreach (array_diff($idsPlanificados, $idsAsignados) as $conductorId) {
                $conductor = $colaboradoresPlanificados->get($conductorId);
                if (! $conductor) {
                    continue;
                }

                $conductores->push([
                    'nombre' => $conductor->nombre_completo,
                    'colaborador_id' => $conductor->id,
                    'cedula' => $conductor->cedula,
                    'asignacion_id' => null,
                    'tiene_evaluacion' => false,
                    'diligenciada_por' => null,
                    'tipo' => 'original',
                    'estado' => 'pendiente',
                    'tiene_evidencia' => false,
                    'reemplazado_por' => null,
                    'puntaje' => null,
                    'porcentaje' => null,
                    'responsable_actual' => true,
                ]);
            }

            return [
                'id' => $inspeccion->id,
                'modulacion_item_id' => $inspeccion->modulacion_item_id,
                'placa' => $inspeccion->placa,
                'fecha' => $inspeccion->fecha->format('Y-m-d'),
                'centro' => $inspeccion->centro,
                'colaborador_nombres' => $inspeccion->colaborador_nombres,
                'diligenciada_por' => $evaluacionActual?->usuarioFlota?->name
                    ?? $asignacionActual?->colaborador?->nombre_completo
                    ?? $inspeccion->usuarioFlota?->name
                    ?? $inspeccion->colaborador_nombres,
                'conductor_realizo' => $evaluacionRealizada?->colaborador?->nombre_completo
                    ?? ($realizada
                        ? ($asignacionActual?->colaborador?->nombre_completo ?? $inspeccion->colaborador_nombres)
                        : null),
                'conductor_pendiente' => $conductores
                    ->where('estado', 'pendiente')
                    ->where('responsable_actual', true)
                    ->pluck('nombre')
                    ->all(),
                'conductores' => $conductores->all(),
                'puntaje' => $respuestasActuales->isNotEmpty() ? $puntaje : null,
                'porcentaje' => $respuestasActuales->isNotEmpty() ? (int) round(($puntaje / 11) * 100) : null,
                'estado' => $realizada ? 'realizada' : 'pendiente',
                'puede_editar' => $esGestion
                    || (
                        $colaboradorRescate !== null
                        && (int) $colaboradorRescate->id === (int) ($inspeccion->colaborador_id ?? 0)
                        && $inspeccion->fecha->format('Y-m-d') === $hoy
                    ),
            ];
        });
    }

    private function mapearConductor(
        VehiculoInspeccion5sAsignacion $asignacion,
        ?VehiculoInspeccion5sAsignacion $asignacionActual
    ): array {
        $evaluacion = $asignacion->evaluacion;
        $respuestas = $evaluacion?->respuestas ?? collect();
        $puntaje = $respuestas->filter(fn ($respuesta): bool => (bool) $respuesta->resultado)->count();
        $tieneEvidencia = $evaluacion?->evidencias->isNotEmpty() ?? false;
        $realizadorId = $evaluacion?->realizado_por_colaborador_id;
        $correspondeAlRealizador = $realizadorId === null
            || (int) $realizadorId === (int) $asignacion->colaborador_id;
        $reemplazadoPor = $asignacion->reemplazado_en !== null
            && $evaluacion?->estado === 'no_aplica'
            && $asignacionActual?->tipo === 'rescate'
            ? ($asignacionActual->colaborador?->nombre_completo
                ?? $asignacionActual->evaluacion?->realizadoPor?->nombre_completo)
            : null;

        return [
            'nombre' => $asignacion->colaborador?->nombre_completo ?? 'Colaborador',
            'colaborador_id' => $asignacion->colaborador_id,
            'cedula' => $asignacion->colaborador?->cedula,
            'realizado_por' => $evaluacion?->realizadoPor?->nombre_completo
                ?? ($tieneEvidencia ? $asignacion->colaborador?->nombre_completo : null),
            'asignacion_id' => $asignacion->id,
            'tiene_evaluacion' => $evaluacion !== null,
            'diligenciada_por' => $evaluacion?->estado === 'realizada' && $tieneEvidencia
                ? ($evaluacion?->realizadoPor?->nombre_completo
                    ?? $evaluacion->usuarioFlota?->name
                    ?? $asignacion->colaborador?->nombre_completo)
                : null,
            'tipo' => $asignacion->tipo,
            'estado' => $evaluacion?->estado ?? 'pendiente',
            'reemplazado_por' => $reemplazadoPor,
            'tiene_evidencia' => $tieneEvidencia,
            'puntaje' => $respuestas->isNotEmpty() && $correspondeAlRealizador ? $puntaje : null,
            'porcentaje' => $respuestas->isNotEmpty() && $correspondeAlRealizador
                ? (int) round(($puntaje / 11) * 100)
                : null,
            'responsable_actual' => $asignacion->id === $asignacionActual?->id,
        ];
    }
}
