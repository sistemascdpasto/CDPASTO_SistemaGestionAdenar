<?php

namespace App\Services\Flota;

use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5sAsignacion;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoKilometroDiario;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Support\MygeotabPlaca;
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

        $datos['kilometros_recorridos_dia'] = $this->kilometrosRecorridosDia(
            $datos['placa'],
            $datos['fecha']
        );
        $datos['kilometraje_anterior'] = $this->kilometrajeAnterior(
            $datos['placa'],
            $datos['fecha']
        );

        return $datos;
    }

    private function kilometrajeAnterior(string $placa, string $fecha): ?int
    {
        $placaNormalizada = strtoupper(trim($placa));
        $vehiculoId = Vehiculo::withTrashed()
            ->whereRaw('UPPER(TRIM(placa)) = ?', [$placaNormalizada])
            ->value('id');

        if ($vehiculoId === null) {
            return null;
        }

        return $this->kilometrajeAnteriorPorVehiculo((int) $vehiculoId, $fecha);
    }

    public function kilometrajeAnteriorPorVehiculo(
        int $vehiculoId,
        string $fecha,
        ?int $inspeccionIgnorada = null
    ): ?int {
        $lectura = $this->lecturasKilometraje($vehiculoId)
            ->whereDate('fecha', '<', $fecha)
            ->when(
                $inspeccionIgnorada !== null,
                fn (Builder $query) => $query->where('inspeccion_id', '!=', $inspeccionIgnorada)
            )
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
        $lectura = $this->lecturasKilometraje($vehiculoId)
            ->whereDate('fecha', '>', $fecha)
            ->when(
                $inspeccionIgnorada !== null,
                fn (Builder $query) => $query->where('inspeccion_id', '!=', $inspeccionIgnorada)
            )
            ->orderBy('fecha')
            ->orderBy('registrado_en')
            ->orderBy('inspeccion_id')
            ->value('kilometraje_actual');

        return $lectura !== null ? (int) $lectura : null;
    }

    private function lecturasKilometraje(int $vehiculoId): Builder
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

    private function kilometrosRecorridosDia(string $placa, string $fecha): ?float
    {
        $registro = VehiculoKilometroDiario::query()
            ->where('fecha', $fecha)
            ->get(['placa', 'distancia_km'])
            ->first(function (VehiculoKilometroDiario $kilometros) use ($placa): bool {
                return MygeotabPlaca::normalizar($kilometros->placa)
                    === MygeotabPlaca::normalizar($placa);
            });

        return $registro ? round((float) $registro->distancia_km, 2) : null;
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

    public function rescatesPendientesParaHistorial(
        string $fechaDesde,
        string $fechaHasta,
        ?string $centro = null
    ): Collection {
        $jornadas = Modulacion::query()
            ->with(['novedades' => fn ($query) => $query->where('rescate', true)])
            ->whereDate('fecha', '>=', $fechaDesde)
            ->whereDate('fecha', '<=', $fechaHasta)
            ->when(
                $centro !== null,
                fn ($query) => $query->where('centro', strtoupper(trim($centro)))
            )
            ->whereHas('novedades', fn ($query) => $query->where('rescate', true))
            ->get();

        $novedades = $jornadas->flatMap(fn (Modulacion $modulacion) => $modulacion->novedades
            ->map(fn ($novedad) => [
                'colaborador_id' => $novedad->colaborador_id,
                'cedula' => trim((string) $novedad->cedula),
                'fecha' => $this->fechaDe($modulacion),
                'centro' => strtoupper(trim((string) $modulacion->centro)),
            ]));

        $colaboradorIds = $novedades->pluck('colaborador_id')->filter()->unique()->values()->all();
        $cedulas = $novedades->pluck('cedula')->filter()->unique()->values()->all();

        if ($colaboradorIds === [] && $cedulas === []) {
            return collect();
        }

        $colaboradoresQuery = Colaborador::query()
            ->where('is_active', true)
            ->where(function ($query) use ($colaboradorIds, $cedulas): void {
                if ($colaboradorIds !== []) {
                    $query->whereIn('id', $colaboradorIds);
                }

                if ($cedulas !== []) {
                    $colaboradorIds !== []
                        ? $query->orWhereIn('cedula', $cedulas)
                        : $query->whereIn('cedula', $cedulas);
                }
            });
        $colaboradores = $colaboradoresQuery->get()->keyBy('id');
        $colaboradoresPorCedula = $colaboradores->keyBy(
            fn (Colaborador $colaborador) => trim((string) $colaborador->cedula)
        );

        $grupos = [];
        foreach ($novedades as $novedad) {
            $colaborador = $colaboradores->get($novedad['colaborador_id'])
                ?? ($novedad['cedula'] !== '' ? $colaboradoresPorCedula->get($novedad['cedula']) : null);
            if (
                ! $colaborador
                || ! str_contains(mb_strtoupper(trim((string) $colaborador->cargo), 'UTF-8'), 'CONDUCTOR')
            ) {
                continue;
            }

            $key = implode('|', [
                $colaborador->id,
                $novedad['fecha'],
                $novedad['centro'],
            ]);
            $grupos[$key] = [
                'colaborador' => $colaborador,
                'fecha' => $novedad['fecha'],
                'centro' => $novedad['centro'],
            ];
        }

        $rescates = [];
        foreach ($grupos as $grupo) {
            /** @var Colaborador $colaborador */
            $colaborador = $grupo['colaborador'];
            $items = $this->itemsPendientesDelRescate(
                $colaborador,
                $grupo['fecha'],
                $grupo['centro']
            );
            $inspecciones = $items->isEmpty()
                ? collect()
                : VehiculoInspeccion5s::query()
                    ->whereIn('modulacion_item_id', $items->pluck('id'))
                    ->with('asignaciones.evaluacion.evidencias')
                    ->get()
                    ->keyBy('modulacion_item_id');

            foreach ($items as $item) {
                $inspeccion = $inspecciones->get($item->id);
                $asignacionRescate = $inspeccion?->asignaciones
                    ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion) =>
                        (int) $asignacion->colaborador_id === (int) $colaborador->id
                        && $asignacion->reemplazado_en === null
                    )
                    ->last();
                $estadoEvaluacionRescate = mb_strtolower(
                    trim((string) ($asignacionRescate?->evaluacion?->estado ?? '')),
                    'UTF-8'
                );

                if (
                    $estadoEvaluacionRescate === 'no_aplica'
                    || ($estadoEvaluacionRescate === 'realizada'
                        && $asignacionRescate->evaluacion->evidencias->isNotEmpty())
                ) {
                    continue;
                }

                $rescates[$colaborador->id] ??= [
                    'id' => (int) $colaborador->id,
                    'nombre' => $colaborador->nombre_completo,
                    'cedula' => $colaborador->cedula,
                    'vehiculos' => [],
                ];
                $rescates[$colaborador->id]['vehiculos'][$item->id] = [
                    'modulacion_item_id' => (int) $item->id,
                    'placa' => strtoupper(trim((string) $item->placa)),
                    'fecha' => $this->fechaDe($item->modulacion),
                    'centro' => strtoupper(trim((string) $item->modulacion->centro)),
                ];
            }
        }

        return collect($rescates)
            ->map(function (array $rescate): array {
                $vehiculos = collect($rescate['vehiculos'])
                    ->sort(fn (array $a, array $b): int =>
                        strcmp($b['fecha'], $a['fecha']) ?: strcmp($a['placa'], $b['placa'])
                    )
                    ->values()
                    ->all();

                return [...$rescate, 'vehiculos' => $vehiculos];
            })
            ->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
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
            ->when($fecha !== null, fn ($query) => $query->whereDate('fecha', $fecha))
            ->when($hasta !== null, fn ($query) => $query->whereDate('fecha', '<=', $hasta))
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
            ->when($fecha !== null, fn ($query) => $query->whereDate('fecha', $fecha))
            ->when(
                $centro !== null,
                fn ($query) => $query->where('centro', strtoupper(trim($centro)))
            )
            ->get();

        if ($jornadasRescate->isEmpty()) {
            return collect();
        }

        return $jornadasRescate
            ->flatMap(function (Modulacion $modulacion): Collection {
                return $modulacion->items
                    ->filter(function (ModulacionItem $item): bool {
                        $inspeccion = VehiculoInspeccion5s::query()
                            ->where('modulacion_item_id', $item->id)
                            ->with(['asignaciones.evaluacion.evidencias', 'evidenciasRelativas'])
                            ->first();

                        if (! $inspeccion) {
                            return true;
                        }

                        if (! $inspeccion->asignaciones()->exists()) {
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
                    ->each(fn (ModulacionItem $item) => $item->setRelation('modulacion', $modulacion));
            })
            ->unique('id')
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
        $vehiculo = Vehiculo::withTrashed()
            ->whereRaw('UPPER(TRIM(placa)) = ?', [$this->normalizarPlaca($item->placa)])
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