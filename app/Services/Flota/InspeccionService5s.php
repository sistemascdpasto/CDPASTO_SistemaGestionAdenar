<?php

namespace App\Services\Flota;

use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5sAsignacion;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Support\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Consulta la planeación de Modulación y determina qué vehículos y qué
 * colaboradores están asignados a una jornada (placa + fecha + centro).
 *
 * Esta es la única fuente de verdad de acceso: si un colaborador no aparece
 * en la planeación de esa fecha, no tiene acceso a la inspección 5S.
 */
class InspeccionService5s
{
    /**
     * Devuelve las jornadas que corresponden al conductor original o a su rescate vigente.
     *
     * @return Collection<int, array{
     *   modulacion_id: int,
     *   modulacion_item_id: int,
     *   placa: string,
     *   placa_adicional: string|null,
     *   centro: string,
     *   fecha: string,
     *   tripulantes: array,
     *   inspeccion_id: int|null,
     *   inspeccion_asignacion_id: int|null,
     *   inspeccion_completada: bool,
     *   inspeccion_realizada_por: mixed,
     * }>
     */
    public function vehiculosDelColaborador(Colaborador $colaborador, ?string $fecha = null, ?string $hasta = null): Collection
    {
        $items = $this->itemsDelColaborador($colaborador, $fecha, $hasta);
        $itemsPendientesRescate = $this->itemsPendientesDelRescate($colaborador, $fecha);
        $items = $items
            ->concat($itemsPendientesRescate)
            ->unique('id')
            ->sortByDesc(fn (ModulacionItem $item) => $this->fechaDe($item->modulacion))
            ->values();
        $idsPendientesRescate = $itemsPendientesRescate->pluck('id')->map(fn ($id) => (int) $id)->all();

        $inspecciones = VehiculoInspeccion5s::query()
            ->whereIn('modulacion_item_id', $items->pluck('id'))
            ->with([
                'colaborador.user',
                'asignaciones.colaborador',
                'asignaciones.evaluacion.evidencias',
                'asignaciones.evaluacion.usuarioFlota',
                'asignaciones.evaluacion.realizadoPor',
            ])
            ->get()
            ->keyBy('modulacion_item_id');

        return $items->filter(function (ModulacionItem $item) use ($colaborador, $inspecciones, $idsPendientesRescate): bool {
            $inspeccion = $inspecciones->get($item->id);
            if (! $inspeccion) {
                return (int) $item->colaborador_id === (int) $colaborador->id
                    || in_array((int) $item->id, $idsPendientesRescate, true)
                    || $this->colaboradorEstaEnItem(
                        $item,
                        (int) $colaborador->id,
                        trim((string) $colaborador->cedula)
                    );
            }

            if ($this->colaboradorEstaEnItem(
                $item,
                (int) $colaborador->id,
                trim((string) $colaborador->cedula)
            )) {
                return true;
            }

            $asignacionDelColaborador = $inspeccion->asignaciones
                ->filter(fn ($asignacion) => (int) $asignacion->colaborador_id === (int) $colaborador->id
                    && $asignacion->evaluacion !== null)
                ->last();
            if ($asignacionDelColaborador) {
                return true;
            }

            $asignacionActual = $inspeccion->asignaciones
                ->filter(fn ($asignacion) => $asignacion->reemplazado_en === null
                    && $asignacion->evaluacion?->estado !== 'no_aplica')
                ->last();

            return $asignacionActual
                ? (int) $asignacionActual->colaborador_id === (int) $colaborador->id
                : (int) $inspeccion->colaborador_id === (int) $colaborador->id;
        })->map(function (ModulacionItem $item) use ($inspecciones, $colaborador) {
            $inspeccion = $inspecciones->get($item->id);
            $asignacionActual = $inspeccion?->asignaciones
                ->filter(fn ($asignacion) => $asignacion->reemplazado_en === null
                    && $asignacion->evaluacion?->estado !== 'no_aplica')
                ->last();
            $asignacionDelColaborador = $inspeccion?->asignaciones
                ->filter(fn ($asignacion) => (int) $asignacion->colaborador_id === (int) $colaborador->id
                    && $asignacion->evaluacion !== null)
                ->last();
            $asignacionVisible = $asignacionDelColaborador ?? $asignacionActual;
            $evaluacion = $asignacionVisible?->evaluacion;
            $completada = $evaluacion
                ? $evaluacion->estado === 'realizada' && $evaluacion->evidencias->isNotEmpty()
                : ($inspeccion?->evidenciasRelativas->isNotEmpty() ?? false);

            return $this->datosDelItem($item) + [
                'inspeccion_id'            => $inspeccion?->id,
                'inspeccion_asignacion_id' => $asignacionVisible?->id,
                'inspeccion_completada'    => $completada,
                'inspeccion_realizada_por' => $evaluacion?->usuarioFlota?->name
                    ?? $asignacionVisible?->colaborador?->nombre_completo
                    ?? ($inspeccion?->colaborador_nombres),
            ];
        });
    }

    /**
     * Datos completos de un item de planeación para pasar al formulario.
     *
     * @return array<string, mixed>|null
     */
    public function datosFormulario(int $modulacionItemId, string $fecha, ?int $colaboradorId = null): ?array
    {
        $item = $this->buscarItemEnFecha($modulacionItemId, $fecha);

        if (! $item) {
            return null;
        }

        $datos = $this->datosDelItem($item);

        $datos['inspeccion'] = VehiculoInspeccion5s::query()
            ->where('modulacion_item_id', $modulacionItemId)
            ->where('fecha', $datos['fecha'])
            ->where('centro', $datos['centro'])
            ->first();

        $datos['kilometraje_anterior'] = $datos['vehiculo_id'] !== null
            ? $this->kilometrajeAnteriorPorVehiculo((int) $datos['vehiculo_id'], $datos['fecha'])
            : null;

        return $datos;
    }

    public function kilometrajeAnteriorPorVehiculo(
        int $vehiculoId,
        string $fecha,
        ?int $inspeccionIgnorada = null
    ): ?int {
        $lectura = $this->lecturasKilometraje($vehiculoId, $fecha, '<', $inspeccionIgnorada)
            ->orderByDesc('fecha')
            ->orderByDesc('registrado_en')
            ->orderByDesc('inspeccion_id')
            ->value('kilometraje_actual');

        return $lectura !== null ? (int) $lectura : null;
    }

    public function kilometrajeSiguientePorVehiculo(
        int $vehiculoId,
        string $fecha,
        ?int $inspeccionIgnorada = null
    ): ?int {
        $lectura = $this->lecturasKilometraje($vehiculoId, $fecha, '>', $inspeccionIgnorada)
            ->orderBy('fecha')
            ->orderBy('registrado_en')
            ->orderBy('inspeccion_id')
            ->value('kilometraje_actual');

        return $lectura !== null ? (int) $lectura : null;
    }

    private function lecturasKilometraje(
        int $vehiculoId,
        string $fecha,
        string $operadorFecha,
        ?int $inspeccionIgnorada
    ): Builder
    {
        $evaluaciones = DB::table('vehiculo_inspeccion_5s_evaluaciones as evaluaciones')
            ->join(
                'vehiculo_inspeccion_5s_asignaciones as asignaciones',
                'asignaciones.id',
                '=',
                'evaluaciones.asignacion_id'
            )
            ->join(
                'vehiculo_inspecciones_5s as inspecciones',
                'inspecciones.id',
                '=',
                'asignaciones.inspeccion_id'
            )
            ->where('inspecciones.vehiculo_id', $vehiculoId)
            ->where('inspecciones.fecha', $operadorFecha, $fecha)
            ->when(
                $inspeccionIgnorada !== null,
                fn (Builder $query) => $query->where('inspecciones.id', '!=', $inspeccionIgnorada)
            )
            ->whereNotNull('evaluaciones.kilometraje_actual')
            ->select([
                'inspecciones.id as inspeccion_id',
                'inspecciones.fecha',
                'evaluaciones.kilometraje_actual',
            ])
            ->selectRaw(
                'COALESCE(evaluaciones.fecha_realizacion, evaluaciones.updated_at, evaluaciones.created_at) as registrado_en'
            );

        $legadas = DB::table('vehiculo_inspecciones_5s as inspecciones')
            ->where('inspecciones.vehiculo_id', $vehiculoId)
            ->where('inspecciones.fecha', $operadorFecha, $fecha)
            ->when(
                $inspeccionIgnorada !== null,
                fn (Builder $query) => $query->where('inspecciones.id', '!=', $inspeccionIgnorada)
            )
            ->whereNotNull('inspecciones.kilometraje_actual')
            ->whereNotExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('vehiculo_inspeccion_5s_asignaciones as asignaciones')
                    ->join(
                        'vehiculo_inspeccion_5s_evaluaciones as evaluaciones',
                        'evaluaciones.asignacion_id',
                        '=',
                        'asignaciones.id'
                    )
                    ->whereColumn('asignaciones.inspeccion_id', 'inspecciones.id')
                    ->whereNotNull('evaluaciones.kilometraje_actual');
            })
            ->select([
                'inspecciones.id as inspeccion_id',
                'inspecciones.fecha',
                'inspecciones.kilometraje_actual',
                'inspecciones.updated_at as registrado_en',
            ]);

        return DB::query()->fromSub($evaluaciones->unionAll($legadas), 'lecturas');
    }

    /**
     * Verifica que el colaborador esté asignado al item y fecha exactos.
     * Usado por el controlador para validar acceso antes de guardar.
     */
    public function validarAcceso(Colaborador $colaborador, int $modulacionItemId, string $fecha): bool
    {
        $item = $this->buscarItemEnFecha($modulacionItemId, $fecha);

        return $item !== null
            && $this->colaboradorEstaEnItem($item, $colaborador->id, $this->cedulaDe($colaborador));
    }

    public function puedeAccederComoRescate(Colaborador $colaborador, int $modulacionItemId, string $fecha): bool
    {
        $item = $this->buscarItemEnFecha($modulacionItemId, $fecha);

        return $item !== null
            && $this->itemsPendientesDelRescate($colaborador, $fecha)
                ->contains(fn (ModulacionItem $pendiente) => (int) $pendiente->id === (int) $item->id);
    }

    public function idsItemsPendientesDelRescate(Colaborador $colaborador, ?string $fecha = null, ?string $centro = null): array
    {
        return $this->itemsPendientesDelRescate($colaborador, $fecha, $centro)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param Collection<int, ModulacionItem> $items
     * @return array<int, array<int, int>>
     */
    public function idsConductoresPlanificadosPorItems(Collection $items): array
    {
        $personasPorItem = [];
        foreach ($items as $item) {
            $tripulacion = $item->tripulacion;
            if (is_string($tripulacion)) {
                $tripulacion = json_decode($tripulacion, true);
            }

            $personasPorItem[(int) $item->id] = array_merge(
                [[
                    'colaborador_id' => $item->colaborador_id,
                    'cedula' => $item->cedula,
                    'cargo' => $item->cargo,
                ]],
                array_values(array_filter(
                    is_array($tripulacion) ? $tripulacion : [],
                    fn ($persona) => is_array($persona)
                ))
            );
        }

        $personas = collect($personasPorItem)->flatten(1);
        $ids = $personas
            ->pluck('colaborador_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();
        $cedulas = $personas
            ->pluck('cedula')
            ->map(fn ($cedula) => trim((string) $cedula))
            ->filter()
            ->unique()
            ->values();
        $colaboradores = collect();
        if ($ids->isNotEmpty() || $cedulas->isNotEmpty()) {
            $colaboradores = Colaborador::query()
                ->where(function ($query) use ($ids, $cedulas): void {
                    if ($ids->isNotEmpty()) {
                        $query->whereIn('id', $ids);
                    }
                    if ($cedulas->isNotEmpty()) {
                        $ids->isNotEmpty()
                            ? $query->orWhereIn('cedula', $cedulas)
                            : $query->whereIn('cedula', $cedulas);
                    }
                })
                ->get();
        }
        $colaboradoresPorId = $colaboradores->keyBy('id');
        $colaboradoresPorCedula = $colaboradores
            ->filter(fn (Colaborador $colaborador) => filled($colaborador->cedula))
            ->keyBy(fn (Colaborador $colaborador) => trim((string) $colaborador->cedula));

        return collect($personasPorItem)
            ->map(function (array $personas) use ($colaboradoresPorId, $colaboradoresPorCedula): array {
                $ids = [];
                foreach ($personas as $persona) {
                    $id = (int) ($persona['colaborador_id'] ?? 0);
                    $colaborador = $id > 0 ? $colaboradoresPorId->get($id) : null;
                    if (! $colaborador && filled($persona['cedula'] ?? null)) {
                        $colaborador = $colaboradoresPorCedula->get(trim((string) $persona['cedula']));
                    }
                    if (! $colaborador) {
                        continue;
                    }

                    $cargo = trim((string) ($persona['cargo'] ?? ''));
                    if ($cargo === '') {
                        $cargo = trim((string) $colaborador->cargo);
                    }
                    if ($this->cargoEsConductor($cargo)) {
                        $ids[] = (int) $colaborador->id;
                    }
                }

                return array_values(array_unique($ids));
            })
            ->all();
    }

    public function conductoresRescateParaHistorial(
        string $fechaDesde,
        string $fechaHasta,
        ?string $centro = null
    ): Collection {
        $jornadas = Modulacion::query()
            ->with(['items' => fn ($query) => $query
                ->whereNotNull('doc_tras')
                ->whereRaw("TRIM(doc_tras) <> ''")
                ->orderBy('id')])
            ->where('fecha', '>=', $fechaDesde)
            ->where('fecha', '<=', $fechaHasta)
            ->when(
                $centro !== null,
                fn ($query) => $query->where('centro', strtoupper(trim($centro)))
            )
            ->get();

        $items = $jornadas
            ->flatMap(fn (Modulacion $modulacion) => $modulacion->items
                ->each(fn (ModulacionItem $item) => $item->setRelation('modulacion', $modulacion)))
            ->unique('id')
            ->values();
        $itemsPendientes = $this->itemsPendientes($items);

        if ($itemsPendientes->isEmpty()) {
            return collect();
        }

        $inspecciones = VehiculoInspeccion5s::query()
            ->whereIn('modulacion_item_id', $itemsPendientes->pluck('id'))
            ->with(['asignaciones.evaluacion.evidencias'])
            ->get()
            ->keyBy('modulacion_item_id');

        return Colaborador::query()
            ->where('is_active', true)
            ->whereNotNull('cargo')
            ->get()
            ->filter(fn (Colaborador $colaborador) => $this->cargoEsConductor($colaborador->cargo))
            ->map(function (Colaborador $colaborador) use ($itemsPendientes, $inspecciones): array {
                $vehiculos = $itemsPendientes
                    ->filter(function (ModulacionItem $item) use ($colaborador, $inspecciones): bool {
                        $asignacion = $inspecciones->get($item->id)?->asignaciones
                            ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion) =>
                                (int) $asignacion->colaborador_id === (int) $colaborador->id
                                && $asignacion->reemplazado_en === null)
                            ->last();
                        $evaluacion = $asignacion?->evaluacion;

                        return $evaluacion === null
                            || mb_strtolower(trim((string) $evaluacion->estado), 'UTF-8') !== 'realizada'
                            || $evaluacion->evidencias->isEmpty();
                    })
                    ->map(fn (ModulacionItem $item) => [
                        'modulacion_item_id' => (int) $item->id,
                        'placa' => strtoupper(trim((string) $item->placa)),
                        'fecha' => $this->fechaDe($item->modulacion),
                        'centro' => strtoupper(trim((string) $item->modulacion->centro)),
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => (int) $colaborador->id,
                    'nombre' => $colaborador->nombre_completo,
                    'cedula' => $colaborador->cedula,
                    'vehiculos' => $vehiculos,
                ];
            })
            ->filter(fn (array $conductor) => $conductor['vehiculos'] !== [])
            ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    private function cargoEsConductor(?string $cargo): bool
    {
        return str_contains(mb_strtoupper(trim((string) $cargo), 'UTF-8'), 'CONDUCTOR');
    }

    public function reemplazarConductoresOriginales(VehiculoInspeccion5s $inspeccion): void
    {
        $ahora = now();
        $originales = $inspeccion->asignaciones()
            ->where('tipo', 'original')
            ->whereNull('reemplazado_en')
            ->get();

        foreach ($originales as $original) {
            $original->update(['reemplazado_en' => $ahora]);
            $original->evaluacion?->update([
                'estado' => 'no_aplica',
                'fecha_realizacion' => null,
                'realizado_por_colaborador_id' => null,
            ]);
        }
    }

    /**
     * Verifica que el colaborador sea el responsable principal del item o
     * haga parte de su tripulación.
     */
    public function colaboradorEstaEnItem(ModulacionItem $item, int $colaboradorId, string $cedula): bool
    {
        return $this->personasDelItem($item)->contains(
            fn (array $persona) => $this->esElColaborador($persona, $colaboradorId, $cedula)
        );
    }

    /**
     * Lista de tripulantes del item para mostrar en la vista, sin duplicados.
     *
     * @return array<int, array{nombres: string, cedula: string, cargo: string}>
     */
    public function tripulantesDelItem(ModulacionItem $item): array
    {
        return $this->personasDelItem($item)
            ->map(fn (array $persona) => [
                'nombres' => trim((string) ($persona['nombres'] ?? '')),
                'cedula'  => trim((string) ($persona['cedula'] ?? '')),
                'cargo'   => trim((string) ($persona['cargo'] ?? '')),
            ])
            ->filter(fn (array $t) => $t['nombres'] !== '')
            // Deduplica por cédula o, si no hay, por nombre
            ->unique(fn (array $t) => $t['cedula'] ?: $t['nombres'], true)
            ->values()
            ->all();
    }

    /**
     * Items de la planeación donde aparece el colaborador, del día más
     * reciente al más antiguo. Cada item queda con su modulación cargada.
     *
     * @return Collection<int, ModulacionItem>
     */
    private function itemsDelColaborador(Colaborador $colaborador, ?string $fecha, ?string $hasta): Collection
    {
        $cedula = $this->cedulaDe($colaborador);
        $itemsPorPlaneacion = Modulacion::with(['items' => fn ($query) => $query
                ->whereNotNull('doc_tras')
                ->whereRaw("TRIM(doc_tras) <> ''")
                ->orderBy('id')])
            ->when($fecha !== null, fn ($query) => $query->where('fecha', $fecha))
            ->when($hasta !== null, fn ($query) => $query->where('fecha', '<=', $hasta))
            ->orderByDesc('fecha')
            ->orderBy('id')
            ->get()
            ->flatMap(fn (Modulacion $modulacion) => $modulacion->items
                ->filter(fn (ModulacionItem $item) => $this->colaboradorEstaEnItem($item, $colaborador->id, $cedula))
                ->each(fn (ModulacionItem $item) => $item->setRelation('modulacion', $modulacion)));

        $itemsAsignados = VehiculoInspeccion5s::query()
            ->whereHas('tripulantes', fn ($query) => $query->where('colaborador_id', $colaborador->id))
            ->with(['modulacionItem.modulacion'])
            ->get()
            ->map(fn (VehiculoInspeccion5s $inspeccion) => $inspeccion->modulacionItem)
            ->filter()
            ->filter(fn (ModulacionItem $item) => filled(trim((string) ($item->doc_tras ?? ''))))
            ->filter(fn (ModulacionItem $item) => $item->modulacion !== null)
            ->filter(fn (ModulacionItem $item) => $fecha === null || $this->fechaDe($item->modulacion) === $fecha)
            ->filter(fn (ModulacionItem $item) => $hasta === null || $this->fechaDe($item->modulacion) <= $hasta);

        return $itemsPorPlaneacion
            ->concat($itemsAsignados)
            ->unique('id')
            ->sortByDesc(fn (ModulacionItem $item) => $this->fechaDe($item->modulacion))
            ->values();
    }

    /**
     * Responsable principal y tripulación (JSON) en una sola lista.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function personasDelItem(ModulacionItem $item): Collection
    {
        $responsable = [
            'colaborador_id' => $item->colaborador_id,
            'nombres'        => $item->nombres,
            'cedula'         => $item->cedula,
            'cargo'          => $item->cargo,
        ];

        return collect([$responsable])
            ->concat(collect($item->tripulacion ?? [])->filter(fn ($miembro) => is_array($miembro)))
            ->values();
    }

    /**
     * Coincidencia por id de colaborador o por cédula.
     *
     * @param array<string, mixed> $persona
     */
    private function esElColaborador(array $persona, int $colaboradorId, string $cedula): bool
    {
        $mismoId = ! empty($persona['colaborador_id'])
            && (int) $persona['colaborador_id'] === $colaboradorId;

        $mismaCedula = $cedula !== ''
            && trim((string) ($persona['cedula'] ?? '')) === $cedula;

        return $mismoId || $mismaCedula;
    }

    /**
     * Devuelve los items pendientes del centro y la fecha donde el colaborador
     * está registrado como rescate activo.
     */
    private function itemsPendientesDelRescate(
        Colaborador $colaborador,
        ?string $fecha = null,
        ?string $centro = null
    ): Collection
    {
        $cedula = $this->cedulaDe($colaborador);
        $jornadasRescate = Modulacion::query()
            ->with(['items' => fn ($query) => $query
                ->whereNotNull('doc_tras')
                ->whereRaw("TRIM(doc_tras) <> ''")
                ->orderBy('id')])
            ->whereHas('novedades', function ($query) use ($colaborador, $cedula): void {
                $query->where('rescate', true)
                    ->where(function ($novedad) use ($colaborador, $cedula): void {
                        $novedad->where('colaborador_id', $colaborador->id);
                        if ($cedula !== '') {
                            $novedad->orWhere('cedula', $cedula);
                        }
                    });
            })
            ->when($fecha !== null, fn ($query) => $query->where('fecha', $fecha))
            ->when(
                $centro !== null,
                fn ($query) => $query->where('centro', strtoupper(trim($centro)))
            )
            ->get();

        if ($jornadasRescate->isEmpty()) {
            return collect();
        }

        $items = $jornadasRescate
            ->flatMap(function (Modulacion $modulacion): Collection {
                return $modulacion->items
                    ->each(fn (ModulacionItem $item) => $item->setRelation('modulacion', $modulacion));
            })
            ->unique('id')
            ->values();

        return $this->itemsPendientes($items);
    }

    private function itemsPendientes(Collection $items): Collection
    {
        $inspeccionesPorItem = VehiculoInspeccion5s::query()
            ->whereIn('modulacion_item_id', $items->pluck('id'))
            ->with(['asignaciones.evaluacion.evidencias', 'evidenciasRelativas'])
            ->get()
            ->groupBy('modulacion_item_id');

        return $items
            ->filter(function (ModulacionItem $item) use ($inspeccionesPorItem): bool {
                $inspeccion = $inspeccionesPorItem->get($item->id)?->first();

                if (! $inspeccion) {
                    return true;
                }

                if ($inspeccion->asignaciones->isEmpty()) {
                    return ! $inspeccion->evidenciasRelativas->isNotEmpty();
                }

                return $inspeccion->asignaciones
                    ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion) =>
                        $asignacion->reemplazado_en === null
                        && $asignacion->evaluacion !== null
                        && mb_strtolower(trim((string) $asignacion->evaluacion->estado), 'UTF-8') !== 'no_aplica')
                    ->contains(fn (VehiculoInspeccion5sAsignacion $asignacion) =>
                        mb_strtolower(trim((string) $asignacion->evaluacion->estado), 'UTF-8') !== 'realizada'
                        || ! $asignacion->evaluacion->evidencias->isNotEmpty());
            })
            ->values();
    }

    /** Devuelve el item solo si existe y su modulación es de la fecha indicada. */
    private function buscarItemEnFecha(int $modulacionItemId, string $fecha): ?ModulacionItem
    {
        $item = ModulacionItem::with('modulacion')->find($modulacionItemId);

        if (
            ! $item?->modulacion
            || ! filled(trim((string) ($item->doc_tras ?? '')))
            || $this->fechaDe($item->modulacion) !== $fecha
        ) {
            return null;
        }

        return $item;
    }

    /**
     * Datos comunes del listado y del formulario.
     *
     * @return array<string, mixed>
     */
    private function datosDelItem(ModulacionItem $item): array
    {
        $modulacion = $item->modulacion;
        $placa = $this->normalizarPlaca($item->placa);
        $vehiculo = Vehiculo::withTrashed()
            ->where('placa', $placa)
            ->first(['id', 'centro']);
        $vehiculo ??= Vehiculo::withTrashed()
            ->whereRaw('UPPER(TRIM(placa)) = ?', [$placa])
            ->first(['id', 'centro']);

        return [
            'modulacion_id'      => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'vehiculo_id'        => $vehiculo?->id,
            'placa'              => $this->normalizarPlaca($item->placa),
            'placa_adicional'    => $item->placa_adicional ? $this->normalizarPlaca($item->placa_adicional) : null,
            'centro'             => $modulacion->centro ?? $vehiculo?->centro ?? '',
            'fecha'              => $this->fechaDe($modulacion),
            'tripulantes'        => $this->tripulantesDelItem($item),
        ];
    }

    private function normalizarPlaca(?string $placa): string
    {
        return strtoupper(trim((string) $placa));
    }

    private function cedulaDe(Colaborador $colaborador): string
    {
        return trim((string) ($colaborador->cedula ?? ''));
    }

    /** Fecha en formato Y-m-d, venga como texto o como objeto Carbon. */
    private function fechaDe(Modulacion $modulacion): string
    {
        return substr((string) $modulacion->fecha, 0, 10);
    }
}