<?php

namespace App\Http\Controllers\Reparto;

use App\Http\Controllers\Controller;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\ModulacionNovedad;
use App\Services\Reparto\ModulacionUbicacionesService;
use App\Services\Reparto\ModulacionTripulacionService;
use App\Services\Reparto\ModulacionPlaneacionService;
use App\Services\Seguridad\ColaboradorCatalogoService;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ModulacionController extends Controller
{
    private const MSG_VIAJE_ELIMINADO      = 'Viaje eliminado de la ruta.';
    private const MSG_RUTA_ELIMINADA       = 'Ruta eliminada porque ya no tenía viajes.';
    private const MSG_PLANEACION_ELIMINADA = 'Planeación eliminada porque no tiene rutas.';

    /* ======================================================================
     |  UBICACIONES
     * ====================================================================== */

    public function departamentos(ModulacionUbicacionesService $ubicaciones): JsonResponse
    {
        return $this->responderUbicaciones(fn () => $ubicaciones->departamentos());
    }

    public function municipios(ModulacionUbicacionesService $ubicaciones): JsonResponse
    {
        return $this->responderUbicaciones(fn () => $ubicaciones->municipios());
    }

    public function registrarMunicipio(Request $request, ModulacionUbicacionesService $ubicaciones): JsonResponse
    {
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
        ]);

        return response()->json([
            'data' => $ubicaciones->registrarMunicipio($validated['nombre']),
        ]);
    }

    public function barrios(Request $request, ModulacionUbicacionesService $ubicaciones): JsonResponse
    {
        $validated = $request->validate([
            'municipio_id' => ['required', 'string', 'max:200'],
        ]);

        return $this->responderUbicaciones(
            fn () => $ubicaciones->barrios($validated['municipio_id']),
            incluirSobreData: false
        );
    }

    public function registrarBarrio(Request $request, ModulacionUbicacionesService $ubicaciones): JsonResponse
    {
        $validated = $request->validate([
            'municipio_id' => ['required', 'string', 'max:200'],
            'nombre'       => ['required', 'string', 'max:200'],
        ]);

        return response()->json([
            'data' => $ubicaciones->registrarBarrio($validated['municipio_id'], $validated['nombre']),
        ]);
    }

    private function responderUbicaciones(callable $consulta, bool $incluirSobreData = true): JsonResponse
    {
        try {
            $resultado = $consulta();

            return response()->json($incluirSobreData ? ['data' => $resultado] : $resultado);
        } catch (ConnectionException|RequestException|RuntimeException $exception) {
            Log::warning('Falló la consulta de ubicaciones de modulación.', [
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'No fue posible cargar las ubicaciones geográficas. Intente nuevamente.',
            ], 502);
        }
    }

    /* ======================================================================
     |  HELPERS DE CENTRO (UC / UD) — toda la separación vive aquí
     * ====================================================================== */

    /** Normaliza y valida que un centro sea 'UC' o 'UD'. Devuelve null si no es válido. */
    private function normalizarCentro(?string $centro): ?string
    {
        $c = strtoupper(trim((string) $centro));
        return in_array($c, ['UC', 'UD'], true) ? $c : null;
    }

    private function normalizarPlaca(mixed $placa): string
    {
        return strtoupper(trim((string) $placa));
    }

    private function placasDelCentro(string $centro): Collection
    {
        return Vehiculo::where('centro', $centro)
            ->pluck('placa')
            ->map(fn ($p) => $this->normalizarPlaca($p))
            ->filter()
            ->unique()
            ->values();
    }

    /** Vehículos activos del centro (sin centro no se listan vehículos). */
    private function vehiculosDelCentro(?string $centro)
    {
        return $centro
            ? Vehiculo::where('is_active', true)
                ->where('centro', $centro)
                ->orderBy('placa')
                ->get(['placa', 'centro'])
            : [];
    }

    /** Colaboradores activos únicamente del centro; sin centro no se devuelve nada. */
    private function colaboradoresDelCentro(ModulacionTripulacionService $tripulacion, ?string $centro)
    {
        return $centro ? $tripulacion->colaboradoresActivos($centro) : [];
    }

    /** Última fecha anterior a $fecha con novedades, SOLO del centro indicado. */
    private function ultimaFechaConNovedades(string $fecha, string $centro): ?string
    {
        return Modulacion::whereHas('novedades')
            ->where('centro', $centro)
            ->whereDate('fecha', '<', $fecha)
            ->orderByDesc('fecha')
            ->value('fecha');
    }

    /** Fijos de la última planeación anterior del MISMO centro (array listo para el front). */
    private function fijosInicialesDelCentro(string $fecha, ?string $centro): array
    {
        $ultima = $centro ? $this->ultimaFechaConNovedades($fecha, $centro) : null;

        return ! $ultima ? [] : ModulacionNovedad::whereHas('modulacion', fn ($q) => $q->whereDate('fecha', $ultima)->where('centro', $centro))
            ->where('fijo', true)
            ->orderBy('orden')
            ->orderBy('observaciones')
            ->orderBy('id')
            ->get(['colaborador_id', 'cedula', 'nombres', 'cargo', 'observaciones', 'orden', 'fijo', 'rescate', 'permiso', 'no_asitio', 'incapacidad', 'vacaciones'])
            ->toArray();
    }

    /** Copia a la planeación existente los fijos de la última planeación del mismo centro. */
    private function sincronizarFijosAnteriores(Modulacion $modulacion, string $fecha, string $centro): void
    {
        $actuales = $modulacion->novedades()->get(['colaborador_id', 'cedula']);
        $bools    = ['rescate', 'permiso', 'no_asitio', 'incapacidad', 'vacaciones'];

        collect($this->fijosInicialesDelCentro($fecha, $centro))
            ->unique(fn ($f) => $f['colaborador_id'] ?: $f['cedula'])
            ->reject(fn ($f) => $f['colaborador_id']
                ? $actuales->contains('colaborador_id', $f['colaborador_id'])
                : $actuales->contains('cedula', $f['cedula']))
            ->each(fn ($f) => $modulacion->novedades()->create(
                array_merge($f, array_map('boolval', Arr::only($f, $bools)), ['fijo' => true])
            ));

        $modulacion->load('novedades');
    }

    /** Planeación exacta de (fecha, centro). Nunca mezcla centros.
     *  Para planeaciones antiguas (centro = null) busca por las placas de la flota del centro. */
    private function buscarModulacion(string $fecha, ?string $centro, bool $actualizarCentroLegacy = true): ?Modulacion
    {
        if (! $centro) return null;

        $base = fn () => Modulacion::with(['items', 'novedades'])->whereDate('fecha', $fecha);

        if ($m = $base()->where('centro', $centro)->first()) return $m;

        $placas = $this->placasDelCentro($centro)->all();

        $legacy = $placas ? $base()->whereNull('centro')
            ->whereHas('items', fn ($q) => $q->whereIn(DB::raw('UPPER(TRIM(placa))'), $placas))
            ->first() : null;

        if ($legacy && $actualizarCentroLegacy) {
            $legacy->updateQuietly(['centro' => $centro]);
        }

        return $legacy;
    }

    /* ======================================================================
     |  VISTAS / CONSULTAS
     * ====================================================================== */

    public function index(
        Request $request,
        ColaboradorCatalogoService $catalogos,
        ModulacionTripulacionService $tripulacion,
        InspeccionService5s $inspecciones,
    ): Response
    {
        $modo   = $request->input('modo') === 'editar' ? 'editar' : 'crear';
        $hoy    = now('America/Bogota');
        $fechaPredeterminada = $modo === 'crear'
            ? $hoy->copy()->addDay()->toDateString()
            : $hoy->toDateString();
        $fecha = trim((string) $request->input('fecha', '')) ?: $fechaPredeterminada;
        $centro = $this->normalizarCentro($request->input('centro'));
        $user   = $request->user();

        // ── Planeación del centro y fecha exactos ────────────────────────────
        $modulacion = $this->buscarModulacion($fecha, $centro);

        // Si ya existe, se pre-cargan los fijos del mismo centro
        // Solo sincronizar si la planeación todavía no tiene novedades fijas propias
        if ($modulacion && ! $modulacion->novedades->contains('fijo', true)) {
            $this->sincronizarFijosAnteriores($modulacion, $fecha, $centro);
        }
        $colaborador = $request->user()?->colaborador;
        $itemsPendientes5s = $colaborador
            ? $inspecciones->idsItemsPendientesDelRescate($colaborador, $fecha, $centro)
            : [];

        return Inertia::render('reparto/modulacion/index', [
            'fecha'          => $fecha,
            'centro'         => $centro,
            'modo'           => $modo,
            'modulacion'     => $modulacion,
            // Fijos iniciales cuando no existe planeación todavía para este (fecha, centro)
            'fijosIniciales' => $modulacion ? [] : $this->fijosInicialesDelCentro($fecha, $centro),
            'colaboradores'  => $this->colaboradoresDelCentro($tripulacion, $centro),
            'cargosCatalogo' => $catalogos->cargos(),
            'vehiculos'      => $this->vehiculosDelCentro($centro),
            'currentUser'    => $user?->name ?? 'Usuario',
            'readOnly'       => $request->boolean('readOnly'),
            'exportExcel'    => $request->boolean('exportExcel'),
            'isAdmin'        => (bool) $user?->hasRole('Administrador'),
            'puedeDiligenciar5sRescate' => $itemsPendientes5s !== [],
            'items5sPendientesRescate' => $itemsPendientes5s,
        ]);
    }

    public function checkFecha(
        Request $request,
        ColaboradorCatalogoService $catalogos,
        ModulacionTripulacionService $tripulacion,
    ): JsonResponse
    {
        $fecha  = trim((string) $request->input('fecha', '')) ?: date('Y-m-d');
        $centro = $this->normalizarCentro($request->input('centro'));

        // Planeación exacta del (fecha, centro) — nunca mezclar
        $soloExistencia = $request->boolean('solo_existencia');
        $modulacion = $this->buscarModulacion($fecha, $centro, actualizarCentroLegacy: ! $soloExistencia);

        if ($soloExistencia) {
            return response()->json([
                'exists'     => (bool) $modulacion,
                'modulacion' => $modulacion,
            ]);
        }

        return response()->json([
            'exists'         => (bool) $modulacion,
            'modulacion'     => $modulacion,
            // Fijos iniciales filtrados por centro cuando no hay planeación todavía
            'fijosIniciales' => $modulacion ? [] : $this->fijosInicialesDelCentro($fecha, $centro),
            'cargosCatalogo' => $catalogos->cargos(),
            'colaboradores'  => $this->colaboradoresDelCentro($tripulacion, $centro),
            'vehiculos'      => $this->vehiculosDelCentro($centro),
        ]);
    }

    public function historial(Request $request): Response
    {
        $fechaDesde    = $request->input('fecha_desde', '');
        $fechaHasta    = $request->input('fecha_hasta', '');
        $placa         = $request->input('placa', '');
        $centro        = $request->input('centro', '');
        $docTransporte = $request->input('doc_transporte', '');
        $search        = trim((string) $request->input('search', ''));
        $perPage       = 20;

        $centroNormalizado = $this->normalizarCentro((string) $centro);
        $placasCentro      = $centroNormalizado ? $this->placasDelCentro($centroNormalizado) : collect();

        $planeaciones = Modulacion::withCount(['items', 'novedades'])
            ->with('items')
            ->when($fechaDesde, fn (Builder $q) => $q->whereDate('fecha', '>=', $fechaDesde))
            ->when($fechaHasta, fn (Builder $q) => $q->whereDate('fecha', '<=', $fechaHasta))
            ->when($placa, fn (Builder $q) => $q->whereHas('items', fn ($i) => $i->where('placa', $this->normalizarPlaca($placa))))
            ->when($docTransporte, fn (Builder $q) => $q->whereHas('items', fn ($i) => $i->where('doc_tras', 'like', "%{$docTransporte}%")))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('items', fn ($i) => $i
                ->where('nombres', 'like', "%{$search}%")
                ->orWhere('cedula', 'like', "%{$search}%")
                ->orWhere(DB::raw('CAST(tripulacion AS ' . (config('database.default') === 'sqlite' ? 'TEXT' : 'CHAR') . ')'), 'like', "%{$search}%")
            ))
            ->when($centroNormalizado, fn (Builder $q) => $this->filtrarPorCentro($q, $centroNormalizado, $placasCentro))
            ->orderBy('fecha', 'desc')
            ->paginate($perPage)
            ->withQueryString();

        $planeaciones->getCollection()->transform(
            fn (Modulacion $mod) => $this->resumirPlaneacion($mod, $centroNormalizado, $placasCentro)
        );

        return Inertia::render('reparto/modulacion/historial', [
            'planeaciones'       => $planeaciones,
            'placas_disponibles' => $this->placasDisponibles($centroNormalizado),
            'filters'            => [
                'fecha_desde'    => $fechaDesde,
                'fecha_hasta'    => $fechaHasta,
                'placa'          => $placa,
                'centro'         => $centro,
                'doc_transporte' => $docTransporte,
                'search'         => $search,
            ],
        ]);
    }

    /**
     * Filtra por la columna `centro`; para planeaciones antiguas (centro null)
     * usa como respaldo las placas de la flota del centro.
     */
    private function filtrarPorCentro(Builder $query, string $centro, Collection $placasCentro): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('centro', $centro)
            ->orWhere(fn (Builder $legacy) => $legacy
                ->whereNull('centro')
                ->whereHas('items', fn ($i) => $i->whereIn(DB::raw('UPPER(TRIM(placa))'), $placasCentro->all()))
            )
        );
    }

    /** Resumen de una planeación para la tabla del historial. */
    private function resumirPlaneacion(Modulacion $mod, ?string $centroNormalizado, Collection $placasCentro): array
    {
        $items = $mod->items;

        return [
            'id'                    => $mod->id,
            'fecha'                 => $mod->fecha,
            'centro'                => $this->resolverCentro($mod, $centroNormalizado, $placasCentro),
            'ud_programado_por'     => $mod->ud_programado_por,
            'despachado_por_nombre' => $mod->despachado_por_nombre,
            'total_rutas'           => $mod->items_count,
            'total_tripulantes'     => $items->sum(fn ($item) => count($item->tripulacion ?? [])),
            'total_novedades'       => $mod->novedades_count,
            'placas'                => $items->pluck('placa')->filter()->unique()->values(),
            'rutas_detalle'         => $items->map(fn (ModulacionItem $item) => $this->detalleRuta($item))->values(),
        ];
    }

    /**
     * Centro de la planeación; si es legacy (null) y tiene una placa del centro buscado,
     * lo infiere y lo guarda para próximas consultas.
     */
    private function resolverCentro(Modulacion $mod, ?string $centroNormalizado, Collection $placasCentro): ?string
    {
        $esLegacyDelCentro = ! $mod->centro
            && $centroNormalizado
            && $mod->items->contains(fn ($item) => $placasCentro->contains($this->normalizarPlaca($item->placa)));

        $esLegacyDelCentro && $mod->updateQuietly(['centro' => $centroNormalizado]);

        return $esLegacyDelCentro ? $centroNormalizado : $mod->centro;
    }

    /** Detalle de una ruta: responsable, destinos, clientes y pesos. */
    private function detalleRuta(ModulacionItem $item): array
    {
        $viajes   = collect(is_array($item->viajes) ? $item->viajes : []);
        $destinos = $viajes->flatMap(fn ($v) => $this->destinosDelViaje($v));

        $municipios = $destinos->pluck('municipio')->filter()->unique()->values();
        $barrios    = $destinos->pluck('barrio')->filter()->unique()->values();

        $destinoCompleto = $municipios->isNotEmpty() && $barrios->isNotEmpty()
            ? "{$municipios->implode(', ')} - {$barrios->implode(', ')}"
            : ($barrios->implode(', ') ?: $municipios->implode(', '));

        $responsable = $this->responsableDeRepartoCompleto($item);

        return [
            'id'                 => $item->id,
            'placa'              => $item->placa,
            'doc_tras'           => trim((string) ($item->doc_tras ?? '')),
            'responsable'        => $responsable['nombres'],
            'responsable_cedula' => $responsable['cedula'],
            'responsable_cargo'  => $responsable['cargo'],
            'tripulantes'        => collect($item->tripulacion ?? [])
                ->filter(fn ($m) => is_array($m))
                ->map(fn ($m) => [
                    'nombres' => trim((string) ($m['nombres'] ?? '')),
                    'cedula'  => trim((string) ($m['cedula'] ?? '')),
                    'cargo'   => trim((string) ($m['cargo'] ?? '')),
                ])
                ->filter(fn ($m) => $m['nombres'] !== '' || $m['cedula'] !== '')
                ->values()
                ->all(),
            'destino'     => $destinoCompleto,
            'municipio'   => $municipios->implode(', '),
            'barrio'      => $barrios->implode(', '),
            'destinos'    => $destinos->all(),
            'cliente'     => $this->unirCampo($viajes, 'cliente'),
            'peso'        => $this->unirCampo($viajes, 'peso'),
        ];
    }

    /**
     * Responsable de reparto con nombres y cédula (para el resaltado
     * del filtro por persona en el historial). Si la tripulación no
     * declara responsable, cae a las columnas del propio item.
     *
     * @return array{nombres: string, cedula: string, cargo: string}
     */
    private function responsableDeRepartoCompleto(ModulacionItem $item): array
    {
        $responsable = $item->responsableDeReparto();

        if ($responsable) {
            return [
                'nombres' => trim((string) ($responsable['nombres'] ?? '')),
                'cedula'  => trim((string) ($responsable['cedula'] ?? '')),
                'cargo'   => trim((string) ($responsable['cargo'] ?? '')),
            ];
        }

        return [
            'nombres' => trim((string) ($item->nombres ?? '')),
            'cedula'  => trim((string) ($item->cedula ?? '')),
            'cargo'   => trim((string) ($item->cargo ?? '')),
        ];
    }

    /** Destinos de un viaje: los de `destinos` si existen; si no, los datos del propio viaje. */
    private function destinosDelViaje(array $viaje): array
    {
        $destinos = ! empty($viaje['destinos']) && is_array($viaje['destinos']) ? $viaje['destinos'] : [$viaje];

        return array_map(fn ($d) => [
            'barrio'    => trim((string) ($d['barrio'] ?? '')),
            'municipio' => trim((string) ($d['lugares'] ?? '')),
        ], $destinos);
    }

    /** Valores únicos y no vacíos de un campo de los viajes, separados por coma. */
    private function unirCampo(Collection $viajes, string $campo): string
    {
        return $viajes
            ->map(fn ($v) => trim((string) ($v[$campo] ?? '')))
            ->reject(fn (string $valor) => $valor === '')
            ->unique()
            ->implode(', ');
    }

    /** Placas del filtro: las usadas en planeaciones y las de la flota, limitadas al centro si hay uno. */
    private function placasDisponibles(?string $centroNormalizado): Collection
    {
        $placasModulacion = ModulacionItem::whereNotNull('placa')
            ->where('placa', '!=', '')
            ->when($centroNormalizado, fn ($q) => $q->whereIn('modulacion_id', Modulacion::select('id')->where('centro', $centroNormalizado)))
            ->distinct()
            ->pluck('placa');

        $placasFlota = Vehiculo::whereNotNull('placa')
            ->where('placa', '!=', '')
            ->when($centroNormalizado, fn ($q) => $q->where('centro', $centroNormalizado))
            ->distinct()
            ->pluck('placa');

        return $placasModulacion
            ->concat($placasFlota)
            ->map(fn ($p) => $this->normalizarPlaca($p))
            ->filter()
            ->unique()
            ->sort()
            ->values();
    }

    /* ======================================================================
     |  GUARDADO (storeBatch y storeBatchApi comparten TODA la lógica)
     * ====================================================================== */

    /** Reglas de validación comunes para guardar una planeación. */
    private function reglasPlaneacion(): array
    {
        return [
            'fecha'                                    => 'required|string|max:255',
            'centro'                                   => 'required|string|in:UC,UD',
            'modo'                                     => 'nullable|string|in:crear,editar',
            'traslado_conflicto'                       => 'nullable|string|in:mezclar,reemplazar,seleccionar',
            'modulacion_id'                            => 'nullable|integer|exists:modulaciones,id',
            'ud_programado_por'                        => 'nullable|string|max:255',
            'despachado_por_colaborador_id'            => 'nullable|exists:colaboradores,id',
            'despachado_por_nombre'                    => 'nullable|string|max:255',
            'rutas'                                    => 'required|array|min:1',
            'rutas.*.id'                               => 'nullable|integer|distinct|exists:modulacion_items,id',
            'rutas.*.placa'                            => 'required|string|max:50',
            'rutas.*.placa_adicional'                  => 'nullable|string|max:50',
            'rutas.*.doc_tras'                         => 'nullable|string|max:100',
            'rutas.*.ud'                               => 'nullable|string|max:100',
            'rutas.*.cargo'                            => 'nullable|string|max:100',
            'rutas.*.reunion'                          => 'nullable|string|max:255',
            'rutas.*.tripulacion'                      => 'nullable|array',
            'rutas.*.tripulacion.*.colaborador_id'     => 'nullable',
            'rutas.*.tripulacion.*.cedula'             => 'nullable|string',
            'rutas.*.tripulacion.*.nombres'            => 'nullable|string',
            'rutas.*.tripulacion.*.cargo'              => 'nullable|string',
            'rutas.*.viajes'                           => 'nullable|array',
            'rutas.*.viajes.*.lugares'                 => 'nullable|string|max:255',
            'rutas.*.viajes.*.barrio'                  => 'nullable|string|max:200',
            'rutas.*.viajes.*.destinos'                => 'nullable|array',
            'rutas.*.viajes.*.destinos.*.lugares'      => 'required|string|max:255',
            'rutas.*.viajes.*.destinos.*.barrio'       => 'nullable|string|max:200',
            'rutas.*.viajes.*.cliente'                 => 'nullable|string|max:255',
            'rutas.*.viajes.*.peso'                    => 'nullable|string|max:100',
            'novedades'                                => 'nullable|array',
            'novedades.*.id'                           => 'nullable|integer',
            'novedades.*.colaborador_id'               => 'nullable|integer',
            'novedades.*.cedula'                       => 'nullable|string|max:50',
            'novedades.*.nombres'                      => 'nullable|string|max:255',
            'novedades.*.cargo'                        => 'nullable|string|max:100',
            'novedades.*.observaciones'                => 'nullable|string',
            'novedades.*.orden'                        => 'nullable|integer|min:0',
            'novedades.*.fijo'                         => 'nullable|boolean',
            'novedades.*.rescate'                      => 'nullable|boolean',
            'novedades.*.permiso'                      => 'nullable|boolean',
            'novedades.*.no_asitio'                    => 'nullable|boolean',
            'novedades.*.incapacidad'                  => 'nullable|boolean',
            'novedades.*.vacaciones'                   => 'nullable|boolean',
        ];
    }

    private function mensajesPlaneacion(): array
    {
        return [
            'centro.required' => 'Debe seleccionar el centro (UC o UD) antes de guardar la planeación.',
            'centro.in'       => 'El centro debe ser UC o UD.',
        ];
    }

    /** Normaliza el centro del request ANTES de validar (acepta "uc", " UD ", etc.). */
    private function prepararCentroDelRequest(Request $request): void
    {
        $request->merge(['centro' => $this->normalizarCentro($request->input('centro'))]);
    }

    private function prepararModoPlaneacion(Request $request): void
    {
        if ($request->filled('modo')) {
            return;
        }

        $request->merge([
            'modo' => $request->filled('modulacion_id') ? 'editar' : 'crear',
        ]);
    }

    public function storeBatch(
        Request $request,
        ModulacionPlaneacionService $planeaciones,
    ): RedirectResponse
    {
        $this->prepararCentroDelRequest($request);
        $this->prepararModoPlaneacion($request);

        $validated = $request->validate(array_merge($this->reglasPlaneacion(), [
            'read_only' => 'nullable|boolean',
            'readOnly'  => 'nullable|boolean',
        ]), $this->mensajesPlaneacion());

        if (! $request->user()?->hasRole('Administrador')) {
            $validated['novedades'] = collect($validated['novedades'] ?? [])
                ->map(fn (array $novedad) => [...$novedad, 'rescate' => false])
                ->all();
        }

        $centro = $validated['centro'];

        if ($error = $planeaciones->validar($validated, $centro)) {
            return redirect()->back()->withErrors(['rutas' => $error]);
        }

        $modulacion = $planeaciones->guardar($validated, $centro, $request->user()?->id);

        $readOnly = $request->has('read_only')
            ? $request->boolean('read_only')
            : ($request->has('readOnly') ? $request->boolean('readOnly') : true);

        $redirectParams = ['fecha' => $modulacion->fecha, 'centro' => $centro];
        if ($readOnly) {
            $redirectParams['readOnly'] = 'true';
        }

        return redirect()
            ->route('reparto.modulacion.index', $redirectParams)
            ->with('success', 'Planeación de ruta guardada exitosamente.');
    }

    /**
     * Guardar la planeación de ruta vía AJAX (auto-guardado).
     *
     * Reutiliza la misma lógica de storeBatch pero devuelve JSON
     * para que el frontend pueda guardar cada viaje sin recargar la página,
     * evitando pérdida de datos si se recarga el navegador.
     */
    public function storeBatchApi(
        Request $request,
        ModulacionPlaneacionService $planeaciones,
    ): JsonResponse
    {
        $this->prepararCentroDelRequest($request);
        $this->prepararModoPlaneacion($request);

        $validated = $request->validate($this->reglasPlaneacion(), $this->mensajesPlaneacion());

        if (! $request->user()?->hasRole('Administrador')) {
            $validated['novedades'] = collect($validated['novedades'] ?? [])
                ->map(fn (array $novedad) => [...$novedad, 'rescate' => false])
                ->all();
        }

        $centro = $validated['centro'];

        if ($error = $planeaciones->validar($validated, $centro)) {
            return response()->json(['message' => $error], 422);
        }

        $modulacion = $planeaciones->guardar($validated, $centro, $request->user()?->id);
        $modulacion->load(['items', 'novedades']);

        return response()->json([
            'success'       => true,
            'message'       => 'Planeación guardada exitosamente.',
            'modulacion_id' => $modulacion->id,
            'modulacion'    => $modulacion,
        ]);
    }

    /* ======================================================================
     |  ELIMINACIONES
     * ====================================================================== */

    public function destroyItem(Request $request, int $id): RedirectResponse
    {
        // Se valida y arma el redirect ANTES de borrar, conservando el centro de la planeación
        $redirect = $this->redirectAfterDeletion($request, $this->centroDeItem($id));

        $mensaje = DB::transaction(function () use ($id): string {
            $item       = ModulacionItem::query()->lockForUpdate()->findOrFail($id);
            $modulacion = Modulacion::query()->lockForUpdate()->findOrFail($item->modulacion_id);

            if ($this->hayOtrasRutas($modulacion, $item)) {
                $item->delete();
                return 'Ruta eliminada de la modulación.';
            }

            return $this->eliminarRutaYPlaneacion($item, $modulacion);
        });

        return $redirect->with('success', $mensaje);
    }

    public function destroyViaje(Request $request, int $id, int $viajeIndex): RedirectResponse
    {
        $redirect = $this->redirectAfterDeletion($request, $this->centroDeItem($id));

        $mensaje = DB::transaction(fn (): string => $this->eliminarViaje($id, $viajeIndex));

        return $redirect->with('success', $mensaje);
    }

    /**
     * Quita el viaje y elimina en cascada la ruta o la planeación si quedan vacías.
     * Devuelve el mensaje de lo que se eliminó.
     */
    private function eliminarViaje(int $id, int $viajeIndex): string
    {
        $item       = ModulacionItem::query()->lockForUpdate()->findOrFail($id);
        $modulacion = Modulacion::query()->lockForUpdate()->findOrFail($item->modulacion_id);
        $viajes     = collect($item->viajes ?? []);

        abort_unless($viajes->has($viajeIndex), 404, 'El viaje solicitado no existe.');

        $restantes = $viajes->except($viajeIndex)->values();

        return match (true) {
            $restantes->isNotEmpty()                 => $this->actualizarViajes($item, $restantes),
            $this->hayOtrasRutas($modulacion, $item) => $this->eliminarRuta($item),
            default                                  => $this->eliminarRutaYPlaneacion($item, $modulacion),
        };
    }

    private function actualizarViajes(ModulacionItem $item, Collection $viajes): string
    {
        $item->update(['viajes' => $viajes->all()]);

        return self::MSG_VIAJE_ELIMINADO;
    }

    private function hayOtrasRutas(Modulacion $modulacion, ModulacionItem $item): bool
    {
        return $modulacion->items()->whereKeyNot($item->getKey())->exists();
    }

    private function eliminarRuta(ModulacionItem $item): string
    {
        $item->delete();

        return self::MSG_RUTA_ELIMINADA;
    }

    private function eliminarRutaYPlaneacion(ModulacionItem $item, Modulacion $modulacion): string
    {
        $item->delete();
        $this->eliminarPlaneacion($modulacion);

        return self::MSG_PLANEACION_ELIMINADA;
    }

    /** Borra una planeación completa con sus rutas y novedades. */
    private function eliminarPlaneacion(Modulacion $modulacion): void
    {
        $modulacion->items()->delete();
        $modulacion->novedades()->delete();
        $modulacion->forceDelete();
    }

    /** Centro (UC/UD) de la planeación a la que pertenece un item. */
    private function centroDeItem(int $itemId): ?string
    {
        $modulacionId = ModulacionItem::whereKey($itemId)->value('modulacion_id');

        return $modulacionId
            ? $this->normalizarCentro(Modulacion::whereKey($modulacionId)->value('centro'))
            : null;
    }

    /**
     * Redirect posterior a un borrado. Siempre conserva el centro:
     * primero el enviado por el front (return_centro), luego el de la planeación.
     */
    private function redirectAfterDeletion(Request $request, ?string $centroModulacion = null): RedirectResponse
    {
        $validated = $request->validate([
            'return_fecha'     => ['nullable', 'date_format:Y-m-d'],
            'return_read_only' => ['nullable', 'boolean'],
            'return_centro'    => ['nullable', 'string', 'max:10'],
        ]);

        return filled($validated['return_fecha'] ?? null)
            ? redirect()->route(
                'reparto.modulacion.index',
                $this->parametrosRetorno($request, $validated, $centroModulacion)
            )
            : back();
    }

    /** Parámetros de retorno: fecha siempre; centro y readOnly solo si aplican. */
    private function parametrosRetorno(Request $request, array $validated, ?string $centroModulacion): array
    {
        $centro = $this->normalizarCentro($validated['return_centro'] ?? null) ?? $centroModulacion;

        return array_filter([
            'fecha'    => $validated['return_fecha'],
            'centro'   => $centro,
            'readOnly' => $request->boolean('return_read_only') ? 'true' : null,
        ]);
    }

    public function destroyModulacion(int $id, Request $request): RedirectResponse
    {
        DB::transaction(fn () => $this->eliminarPlaneacion(
            Modulacion::query()->lockForUpdate()->findOrFail($id)
        ));

        // Preservar los filtros activos para que la redirección vuelva al mismo contexto
        $params = array_filter([
            'centro'         => $this->normalizarCentro($request->input('centro')),
            'fecha_desde'    => $request->input('fecha_desde'),
            'fecha_hasta'    => $request->input('fecha_hasta'),
            'placa'          => $request->input('placa'),
            'doc_transporte' => $request->input('doc_transporte'),
        ], fn ($v) => $v !== null && $v !== '');

        return redirect()->route('reparto.modulacion.historial', $params)
            ->with('success', 'Planeación de ruta eliminada exitosamente.');
    }

    /* ======================================================================
     |  NOVEDADES
     * ====================================================================== */

    public function storeNovedad(Request $request): RedirectResponse
    {
        $this->prepararCentroDelRequest($request);

        $validated = $request->validate([
            'fecha'          => 'required|string',
            'centro'         => 'required|string|in:UC,UD',
            'colaborador_id' => 'nullable',
            'cedula'         => 'nullable|string|max:100',
            'nombres'        => 'nullable|string|max:255',
            'cargo'          => 'nullable|string|max:100',
            'fijo'           => 'nullable|boolean',
            'rescate'        => 'nullable|boolean',
            'permiso'        => 'nullable|boolean',
            'incapacidad'    => 'nullable|boolean',
            'vacaciones'     => 'nullable|boolean',
        ], $this->mensajesPlaneacion());

        // La novedad se asocia a la planeación (fecha, centro) — nunca a la de otro centro
        $modulacion = Modulacion::firstOrCreate(
            ['fecha' => $validated['fecha'], 'centro' => $validated['centro']],
            ['ud_programado_por' => $request->user()?->name, 'user_id' => $request->user()?->id]
        );

        $modulacion->novedades()->create([
            'colaborador_id' => ! empty($validated['colaborador_id']) ? (int) $validated['colaborador_id'] : null,
            'cedula'         => $validated['cedula'] ?? null,
            'nombres'        => $validated['nombres'] ?? null,
            'cargo'          => $validated['cargo'] ?? null,
            'fijo'           => ! empty($validated['fijo']),
            'rescate'        => $request->user()?->hasRole('Administrador')
                ? ! empty($validated['rescate'])
                : false,
            'permiso'        => ! empty($validated['permiso']),
            'incapacidad'    => ! empty($validated['incapacidad']),
            'vacaciones'     => ! empty($validated['vacaciones']),
            'orden'          => ($modulacion->novedades()->max('orden') ?? -1) + 1,
        ]);

        return redirect()->back()->with('success', 'Novedad agregada exitosamente.');
    }

    public function destroyNovedad(int $id): RedirectResponse|JsonResponse
    {
        $novedad = ModulacionNovedad::with('modulacion')->findOrFail($id);

        DB::transaction(function () use ($novedad): void {
            if ($novedad->fijo) {
                $this->quitarFijoEnCascada($novedad);
            }

            $novedad->delete();
        });

        return request()->expectsJson()
            ? response()->json(['success' => true, 'message' => 'Novedad eliminada.'])
            : back()->with('success', 'Novedad eliminada.');
    }

    /**
     * Quita el fijo de las demás novedades del mismo colaborador (y centro, si lo hay)
     * para que sincronizarFijosAnteriores no lo vuelva a propagar.
     */
    private function quitarFijoEnCascada(ModulacionNovedad $novedad): void
    {
        $centro         = $novedad->modulacion?->centro;
        $campoIdentidad = $novedad->colaborador_id ? 'colaborador_id' : 'cedula';

        ModulacionNovedad::query()
            ->whereKeyNot($novedad->getKey())
            ->where('fijo', true)
            ->where($campoIdentidad, $novedad->{$campoIdentidad})
            ->whereHas('modulacion', fn ($q) => $q->when($centro, fn ($q) => $q->where('centro', $centro)))
            ->update(['fijo' => false]);
    }

    public function updateNovedad(Request $request, int $id): RedirectResponse
    {
        abort_unless(
            $request->user()?->hasRole('Administrador')
                || ! $request->exists('rescate'),
            403,
            'Solo Administrador puede modificar el rescate.'
        );

        $novedad = ModulacionNovedad::findOrFail($id);

        $validated = $request->validate([
            'fijo'          => 'boolean',
            'rescate'       => 'boolean',
            'permiso'       => 'boolean',
            'no_asitio'     => 'boolean',
            'incapacidad'   => 'boolean',
            'vacaciones'    => 'boolean',
            'observaciones' => 'nullable|string',
        ]);

        $novedad->update($validated);
        if (array_key_exists('observaciones', $validated) && $novedad->modulacion) {
            $this->ordenarNovedadesEnBaseDeDatos($novedad->modulacion);
        }

        return redirect()->back()->with('success', 'Novedad de colaborador actualizada.');
    }

    private function ordenarNovedadesEnBaseDeDatos(Modulacion $modulacion): void
    {
        $idsOrdenados = ModulacionNovedad::query()
            ->where('modulacion_id', $modulacion->id)
            ->orderByRaw("CASE WHEN observaciones IS NULL OR TRIM(observaciones) = '' THEN 1 ELSE 0 END")
            ->orderBy('observaciones')
            ->orderBy('id')
            ->pluck('id');

        foreach ($idsOrdenados as $orden => $id) {
            ModulacionNovedad::whereKey($id)->update(['orden' => $orden]);
        }
    }

    /* ======================================================================
     |  ÚLTIMA RUTA POR PLACA
     * ====================================================================== */

    /**
     * Devuelve los datos de la última ruta registrada para una placa (fecha anterior disponible),
     * excluyendo la fecha actual y SOLO dentro del centro indicado.
     */
    public function ultimaRutaPlaca(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'placa'  => 'required|string|max:50',
            'fecha'  => 'nullable|string|max:20',
            'centro' => 'nullable|string|max:10',
        ]);

        $placa       = $this->normalizarPlaca($validated['placa']);
        $fechaActual = $validated['fecha'] ?? date('Y-m-d');
        $centro      = $this->normalizarCentro($validated['centro'] ?? null);

        // Sin centro válido no se busca: evitaría traer datos del otro centro
        if (! $centro) {
            return response()->json(['found' => false]);
        }

        $item = ModulacionItem::join('modulaciones', 'modulaciones.id', '=', 'modulacion_items.modulacion_id')
            ->whereNull('modulaciones.deleted_at')
            ->whereDate('modulaciones.fecha', '<', $fechaActual)
            ->where('modulaciones.centro', $centro)
            ->where('modulacion_items.placa', $placa)
            ->orderByDesc('modulaciones.fecha')
            ->select('modulacion_items.*', 'modulaciones.fecha as fecha_modulacion')
            ->first();

        if (! $item) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found'           => true,
            'fecha_origen'    => $item->fecha_modulacion,
            'doc_tras'        => $item->doc_tras,
            'cargo'           => $item->cargo,
            'placa_adicional' => $item->placa_adicional,
            'tripulacion'     => is_string($item->tripulacion) ? json_decode($item->tripulacion, true) ?? [] : ($item->tripulacion ?? []),
            'viajes'          => is_string($item->viajes) ? json_decode($item->viajes, true) ?? [] : ($item->viajes ?? []),
        ]);
    }
}