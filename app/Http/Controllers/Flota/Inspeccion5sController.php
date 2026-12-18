<?php

namespace App\Http\Controllers\Flota;

use App\Exports\Flota\Inspeccion5sExport;
use App\Http\Controllers\Controller;
use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sEvaluacionConductor;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class Inspeccion5sController extends Controller
{
    private const ZONA = 'America/Bogota';

    private const ROLES_GESTION = ['Administrador', 'Flota'];

    private const CENTROS = ['UC', 'UD'];

    // ── Vista principal: vehículos asignados al colaborador ───────────────────

    public function index(Request $request, InspeccionService5s $servicio): Response|RedirectResponse
    {
        if ($this->esGestion($request)) {
            return redirect()->route('flota.inspecciones-5s.historial');
        }

        $colaborador = $this->colaboradorDelUsuario($request);
        $hoy         = $this->hoy();
        $fecha       = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$hoy],
        ])['fecha'] ?? null;

        $props = match ($colaborador) {
            null    => [
                'vehiculos_asignados' => [],
                'sin_colaborador'     => true,
            ],
            default => [
                'vehiculos_asignados' => $this->vehiculosConEstado($request, $servicio, $colaborador, $fecha, $hoy),
                'sin_colaborador'     => false,
                'colaborador_nombre'  => $this->nombreCompleto($colaborador),
            ],
        };

        return Inertia::render('flota/inspecciones-5s/index', [
            ...$props,
            'fecha' => $fecha ?? '',
            'hoy'   => $hoy,
        ]);
    }

    // ── Formulario de nueva inspección ────────────────────────────────────────

    public function create(Request $request, InspeccionService5s $servicio): Response|RedirectResponse
    {
        if ($this->esGestion($request)) {
            $validated = $request->validate([
                'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
                'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoy()],
            ]);

            return $this->formularioGestionPendiente(
                $request,
                $servicio,
                (int) $validated['modulacion_item_id'],
                $validated['fecha']
            );
        }

        $colaborador = $this->colaboradorObligatorio($request);
        $this->autorizarDiligenciamiento($colaborador);
        $fecha       = $this->fechaValida($request->input('fecha'));

        // Solo se puede diligenciar el día correspondiente
        return match ($fecha === $this->hoy()) {
            false => redirect()
                ->route('flota.inspecciones-5s.index')
                ->with('error', 'La inspección 5S solo puede diligenciarse el mismo día de la jornada.'),
            true  => $this->formulario(
                $servicio,
                $colaborador,
                (int) $request->input('modulacion_item_id'),
                $fecha,
                (string) $request->user()->name
            ),
        };
    }

    // ── Editar inspección ─────────────────────────────────────────────────────

    public function edit(Request $request, InspeccionService5s $servicio, int $id): Response
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'criterios.responsable',
            'modulacionItem',
        ])->findOrFail($id);

        $this->autorizarEdicion($request, $servicio, $inspeccion);

        return Inertia::render(
            'flota/inspecciones-5s/create',
            $this->datosFormularioInspeccion($request, $servicio, $inspeccion)
        );
    }

    public function createEvaluacionConductor(Request $request, InspeccionService5s $servicio, int $id): Response
    {
        abort_unless($this->esGestion($request), 403, 'Solo Flota o Administrador puede evaluar conductores adicionales.');

        $inspeccion = VehiculoInspeccion5s::with('modulacionItem')->findOrFail($id);
        $datos = $this->datosFormularioInspeccion($request, $servicio, $inspeccion, true);

        return Inertia::render('flota/inspecciones-5s/create', [
            ...$datos,
            'criterios' => [],
            'conductor_rescate_id' => null,
            'conductor_rescate_nombre' => null,
            'conductores_rescate' => collect($this->conductoresDisponiblesRescate())
                ->reject(fn (array $conductor) => in_array($conductor['id'], [
                    $inspeccion->colaborador_id,
                    $inspeccion->colaborador_rescate_id,
                ], true))
                ->reject(fn (array $conductor) => $inspeccion->evaluacionesConductores
                    ->contains('colaborador_id', $conductor['id']))
                ->values()
                ->all(),
            'evaluaciones_conductores' => [],
            'evaluacion_conductor' => true,
            'solo_lectura' => false,
            'firma_conductor_url' => null,
            'nombre_firma_conductor' => '',
            'puede_firmar_conductor' => false,
            'firma_flota_url' => null,
            'nombre_firma_flota' => '',
            'puede_firmar_flota' => false,
        ]);
    }

    public function storeEvaluacionConductor(Request $request, int $id): RedirectResponse
    {
        abort_unless($this->esGestion($request), 403, 'Solo Flota o Administrador puede evaluar conductores adicionales.');

        $inspeccion = VehiculoInspeccion5s::findOrFail($id);
        $reglas = $this->reglas($request, esGestion: true);
        $reglas['firma_flota'] = ['prohibited'];
        $reglas['conductor_rescate_id'] = [
            'required',
            'integer',
            function (string $attribute, mixed $value, \Closure $fail) use ($inspeccion): void {
                if (! $this->conductorRescateEsValido((int) $value)) {
                    $fail('Selecciona un conductor activo válido.');

                    return;
                }

                if (
                    (int) $value === (int) $inspeccion->colaborador_id
                    || (int) $value === (int) $inspeccion->colaborador_rescate_id
                    || $inspeccion->evaluacionesConductores()->where('colaborador_id', (int) $value)->exists()
                ) {
                    $fail('Este conductor ya tiene una calificación para esta inspección.');
                }
            },
        ];

        $validated = $request->validate($reglas, $this->mensajes());
        $conductor = $this->conductorRescateSeleccionado($validated['conductor_rescate_id']);
        $criterios = collect(VehiculoInspeccion5s::criterioKeys())
            ->mapWithKeys(fn (string $criterio) => [
                $criterio => [
                    'resultado' => (bool) $validated['criterios'][$criterio]['resultado'],
                    'accion_correctiva' => trim((string) ($validated['criterios'][$criterio]['accion_correctiva'] ?? '')),
                ],
            ])
            ->all();

        $inspeccion->evaluacionesConductores()->create([
            'colaborador_id' => $conductor->id,
            'colaborador_nombres' => $this->nombreCompleto($conductor),
            'colaborador_cedula' => $conductor->cedula,
            'responsable_id' => $request->user()->id,
            'criterios' => $criterios,
        ]);

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "La calificación de {$this->nombreCompleto($conductor)} quedó registrada.");
    }

    public function showPendiente(Request $request, InspeccionService5s $servicio, int $modulacionItemId): Response|RedirectResponse
    {
        abort_unless(
            $this->esGestion($request),
            403,
            'Solo el personal de Flota o Administradores pueden consultar jornadas pendientes.'
        );

        $fecha = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
        ])['fecha'];

        return $this->formularioGestionPendiente($request, $servicio, $modulacionItemId, $fecha, true);
    }

    // ── Actualizar inspección ─────────────────────────────────────────────────

    public function update(Request $request, InspeccionService5s $servicio, int $id): RedirectResponse
    {
        $inspeccion = VehiculoInspeccion5s::with('criterios')->findOrFail($id);
        $this->autorizarEdicion($request, $servicio, $inspeccion);
        $esGestion = $this->esGestion($request);
        $validated = $request->validate(
            $this->reglas(
                $request,
                true,
                array_values($inspeccion->evidencias ?? []),
                $esGestion,
                $inspeccion
            ),
            $this->mensajes()
        );

        // array_key_exists distingue entre una clave ausente y una enviada como null.
        $kilometrajeFueEnviado = array_key_exists('kilometraje_actual', $validated);
        $kilometrajeNuevo      = $validated['kilometraje_actual'] ?? null;

        if ($kilometrajeNuevo !== null) {
            $this->validarKilometraje(
                $inspeccion->placa,
                $inspeccion->fecha->toDateString(),
                (int) $kilometrajeNuevo,
                $inspeccion->id
            );
        }

        $evidenciasOriginales = array_values($inspeccion->evidencias ?? []);
        $evidenciasAEliminar = $validated['evidencias_eliminar'] ?? [];
        $evidencias = array_values(array_diff($evidenciasOriginales, $evidenciasAEliminar));
        $evidenciasModificadas = $evidenciasAEliminar !== [];
        if ($request->hasFile('evidencias')) {
            $evidencias = array_merge(
                $evidencias,
                $this->guardarEvidencias($request, $inspeccion->placa) ?? []
            );
            $evidenciasModificadas = true;
        }

        $actualizacion = [];

        if ($kilometrajeFueEnviado) {
            $actualizacion['kilometraje_actual'] = $kilometrajeNuevo;
        }

        if (array_key_exists('observaciones_generales', $validated)) {
            $actualizacion['observaciones_generales'] = $validated['observaciones_generales'];
        }

        if ($esGestion && array_key_exists('conductor_rescate_id', $validated)) {
            $conductorRescate = $this->conductorRescateSeleccionado($validated['conductor_rescate_id']);
            $actualizacion += [
                'colaborador_rescate_id' => $conductorRescate?->id,
                'colaborador_rescate_nombres' => $conductorRescate
                    ? $this->nombreCompleto($conductorRescate)
                    : null,
                'colaborador_rescate_cedula' => $conductorRescate?->cedula,
            ];
        }

        if ($evidenciasModificadas) {
            $actualizacion['evidencias'] = $evidencias;
        }

        $firmasAnterioresAEliminar = [];

        if ($request->hasFile('firma_conductor')) {
            if ($inspeccion->firma_conductor_path) {
                $firmasAnterioresAEliminar[] = $inspeccion->firma_conductor_path;
            }

            $actualizacion += [
                'firma_conductor_path' => $this->guardarFirma($request->file('firma_conductor'), $inspeccion->placa),
                'nombre_firma_conductor' => $request->user()->name,
                'firma_conductor_user_id' => $request->user()->id,
            ];
        }

        if ($request->hasFile('firma_flota')) {
            if ($inspeccion->firma_flota_path) {
                $firmasAnterioresAEliminar[] = $inspeccion->firma_flota_path;
            }

            $actualizacion += [
                'firma_flota_path' => $this->guardarFirma($request->file('firma_flota'), $inspeccion->placa),
                'nombre_firma_flota' => $request->user()->name,
                'firma_flota_user_id' => $request->user()->id,
            ];
        }

        DB::transaction(function () use ($inspeccion, $validated, $actualizacion): void {
            if ($actualizacion !== []) {
                $inspeccion->update($actualizacion);
            }

            $this->actualizarCriterios($inspeccion, $validated['criterios'] ?? []);
        });

        $archivosAEliminar = array_values(array_unique([
            ...$evidenciasAEliminar,
            ...$firmasAnterioresAEliminar,
        ]));
        $archivosEliminados = $archivosAEliminar === []
            || Storage::disk('public')->delete($archivosAEliminar);

        if (! $archivosEliminados) {
            Log::warning('No se pudieron eliminar todos los archivos reemplazados o retirados de una inspección 5S.', [
                'inspeccion_id' => $inspeccion->id,
                'cantidad_archivos' => count($archivosAEliminar),
            ]);

            return back()->with('error', 'La inspección se actualizó, pero no se pudieron eliminar todos los archivos reemplazados o retirados del almacenamiento.');
        }

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "Inspección 5S del vehículo {$inspeccion->placa} actualizada exitosamente.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        abort_unless(
            $this->esGestion($request),
            403,
            'Solo el personal de Flota o Administradores pueden eliminar inspecciones.'
        );

        $inspeccion = VehiculoInspeccion5s::findOrFail($id);
        $archivos = array_filter([
            ...($inspeccion->evidencias ?? []),
            $inspeccion->firma_conductor_path,
            $inspeccion->firma_flota_path,
        ]);
        $inspeccion->delete();

        $archivosEliminados = $archivos === [] || Storage::disk('public')->delete($archivos);

        if (! $archivosEliminados) {
            Log::warning('No se pudieron eliminar todas las evidencias y firmas de una inspección 5S eliminada.', [
                'inspeccion_id' => $id,
                'cantidad_archivos' => count($archivos),
            ]);

            return back()->with('error', 'La inspección se eliminó de la base de datos, pero no se pudieron eliminar todas sus evidencias o firmas.');
        }

        return back()->with('success', "La inspección 5S del vehículo {$inspeccion->placa} fue eliminada permanentemente.");
    }

    // ── Guardar inspección ────────────────────────────────────────────────────

    public function store(Request $request, InspeccionService5s $servicio): RedirectResponse
    {
        $esGestion = $this->esGestion($request);
        $colaborador = $esGestion ? null : $this->colaboradorObligatorio($request);

        if (! $esGestion) {
            $this->autorizarDiligenciamiento($colaborador);
        }

        $validated = $request->validate($this->reglas($request, esGestion: $esGestion), $this->mensajes());
        $conductorRescate = $esGestion
            ? $this->conductorRescateSeleccionado($validated['conductor_rescate_id'] ?? null)
            : null;

        // Regla de fecha en el backend (no confiar solo en el frontend)
        throw_unless(
            $esGestion
                ? $validated['fecha'] <= $this->hoy()
                : $validated['fecha'] === $this->hoy(),
            ValidationException::withMessages([
                'fecha' => $esGestion
                    ? 'No se pueden registrar inspecciones en jornadas futuras.'
                    : 'La inspección 5S solo puede registrarse el mismo día de la jornada.',
            ])
        );

        if (! $esGestion) {
            $this->autorizarAsignacion(
                $servicio,
                $colaborador,
                (int) $validated['modulacion_item_id'],
                $validated['fecha']
            );
        }

        $item   = ModulacionItem::with('modulacion')->findOrFail($validated['modulacion_item_id']);
        $placa  = Str::of((string) $item->placa)->trim()->upper()->toString();
        $centro = $item->modulacion->centro
            ?? Vehiculo::where('placa', $placa)->value('centro')
            ?? '';

        $datosFormulario = $servicio->datosFormulario((int) $item->id, $validated['fecha']);
        abort_unless((bool) $datosFormulario, 404, 'La jornada no coincide con la fecha indicada.');

        if ($datosFormulario['inspeccion']) {
            return redirect()
                ->route('flota.inspecciones-5s.show', $datosFormulario['inspeccion']->id)
                ->with('error', 'Esta jornada ya tiene una inspección registrada.');
        }

        $this->evitarDuplicado($placa, $validated['fecha'], $centro);

        // Gestión puede registrar sin kilometraje; conductor siempre lo requiere.
        if (isset($validated['kilometraje_actual']) && $validated['kilometraje_actual'] !== null) {
            $this->validarKilometraje($placa, $validated['fecha'], (int) $validated['kilometraje_actual']);
        }

        $evidencias = $this->guardarEvidencias($request, $placa);
        $firmaConductorPath = $esGestion ? null : $this->guardarFirma($request->file('firma_conductor'), $placa);
        $firmaFlotaPath = $esGestion ? $this->guardarFirma($request->file('firma_flota'), $placa) : null;
        $usuario = $request->user();
        $tripulanteResponsable = collect($servicio->tripulantesDelItem($item))->first();
        $colaboradorId = $colaborador?->id ?? $item->colaborador_id;
        $colaboradorNombres = $colaborador
            ? $this->nombreCompleto($colaborador)
            : (trim((string) ($item->nombres ?? '')) ?: ($tripulanteResponsable['nombres'] ?? 'Sin colaborador asignado'));
        $colaboradorCedula = $colaborador?->cedula ?? $item->cedula ?? $tripulanteResponsable['cedula'] ?? null;

        $inspeccion = DB::transaction(function () use (
            $validated,
            $item,
            $placa,
            $centro,
            $colaboradorId,
            $colaboradorNombres,
            $colaboradorCedula,
            $conductorRescate,
            $evidencias,
            $firmaConductorPath,
            $firmaFlotaPath,
            $usuario,
            $esGestion
        ): VehiculoInspeccion5s {
            $inspeccion = VehiculoInspeccion5s::create(
                collect($validated)
                    ->only(['modulacion_item_id', 'fecha', 'kilometraje_actual', 'observaciones_generales'])
                    ->merge([
                        // Se toma del item para que no pueda llegar una modulación ajena
                        'modulacion_id' => $item->modulacion_id,
                        'placa' => $placa,
                        'centro' => $centro,
                        'colaborador_id' => $colaboradorId,
                        'colaborador_nombres' => $colaboradorNombres,
                        'colaborador_cedula' => $colaboradorCedula,
                        'colaborador_rescate_id' => $conductorRescate?->id,
                        'colaborador_rescate_nombres' => $conductorRescate
                            ? $this->nombreCompleto($conductorRescate)
                            : null,
                        'colaborador_rescate_cedula' => $conductorRescate?->cedula,
                        'evidencias' => $evidencias,
                        'firma_conductor_path' => $firmaConductorPath,
                        'nombre_firma_conductor' => $esGestion ? null : $usuario->name,
                        'firma_conductor_user_id' => $esGestion ? null : $usuario->id,
                        'firma_flota_path' => $firmaFlotaPath,
                        'nombre_firma_flota' => $esGestion ? $usuario->name : null,
                        'firma_flota_user_id' => $esGestion ? $usuario->id : null,
                    ])
                    ->all()
            );

            $this->guardarCriterios($inspeccion, $validated['criterios']);

            return $inspeccion;
        });

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "Inspección 5S del vehículo {$placa} registrada exitosamente.");
    }

    // ── Detalle de una inspección ─────────────────────────────────────────────

    public function show(Request $request, InspeccionService5s $servicio, int $id): Response
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'modulacionItem.modulacion',
            'colaborador',
            'criterios.responsable',
        ])
            ->findOrFail($id);

        abort_unless(
            $this->esGestion($request) || $this->participaEnInspeccion($request, $servicio, $inspeccion),
            403,
            'No tienes acceso a esta inspección.'
        );

        return Inertia::render(
            'flota/inspecciones-5s/create',
            [
                ...$this->datosFormularioInspeccion($request, $servicio, $inspeccion, true),
                'puede_ver_historial' => $this->esGestion($request),
            ]
        );
    }

    public function exportarExcel(Request $request, InspeccionService5s $servicio, int $id): BinaryFileResponse
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'modulacionItem.modulacion',
            'colaborador',
            'criterios.responsable',
        ])->findOrFail($id);

        abort_unless(
            $this->esGestion($request) || $this->participaEnInspeccion($request, $servicio, $inspeccion),
            403,
            'No tienes acceso a esta inspección.'
        );

        $tripulantes = $this->tripulantesInspeccion($servicio, $inspeccion);
        $nombreArchivo = 'Inspeccion_5S_'.Str::slug($inspeccion->placa, '_')
            .'_'.$inspeccion->fecha->format('Ymd').'.xlsx';

        return Excel::download(new Inspeccion5sExport($inspeccion, $tripulantes), $nombreArchivo);
    }

    // ── Historial paginado (solo Administrador / Flota) ───────────────────────

    public function historial(Request $request): Response
    {
        abort_unless(
            $this->esGestion($request),
            403,
            'Solo el personal de Flota o Administradores pueden acceder al historial.'
        );

        $hoy = $this->hoy();
        $fechaDesde = $request->input('fecha_desde') ?: $hoy;
        $fechaHasta = $request->input('fecha_hasta') ?: $hoy;
        $placa      = trim((string) $request->input('placa', ''));
        $centro     = $request->input('centro', '');
        $validated = $request->validate([
            'colaborador' => ['nullable', 'string', 'max:100'],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_desde'],
            'estado' => ['nullable', 'in:todos,realizadas,pendientes'],
        ]);
        $colaborador = trim((string) ($validated['colaborador'] ?? ''));
        $estado = $validated['estado'] ?? 'todos';

        $inspeccionesQuery = VehiculoInspeccion5s::query()
            ->whereDate('fecha', '>=', $fechaDesde)
            ->whereDate('fecha', '<=', $fechaHasta)
            ->when($placa !== '', fn ($q) => $q->where('placa', 'like', "%{$placa}%"))
            ->when(in_array($centro, self::CENTROS, true), fn ($q) => $q->where('centro', $centro))
            ->when($colaborador !== '', fn ($q) => $q->where(
                fn ($subquery) => $subquery
                    ->where('colaborador_nombres', 'like', "%{$colaborador}%")
                    ->orWhere('colaborador_cedula', 'like', "%{$colaborador}%")
                    ->orWhere('colaborador_rescate_nombres', 'like', "%{$colaborador}%")
                    ->orWhere('colaborador_rescate_cedula', 'like', "%{$colaborador}%")
            ));

        $inspeccionesRealizadas = (clone $inspeccionesQuery)->count();
        $inspeccionesFaltantes = ModulacionItem::query()
            ->whereHas('modulacion', fn ($query) => $query
                ->whereDate('fecha', '>=', $fechaDesde)
                ->whereDate('fecha', '<=', $fechaHasta)
                ->when(
                    in_array($centro, self::CENTROS, true),
                    fn ($query) => $query->where('centro', $centro)
                ))
            ->when($placa !== '', fn ($query) => $query->where('placa', 'like', "%{$placa}%"))
            ->when($colaborador !== '', fn ($query) => $query->where(
                fn ($subquery) => $subquery
                    ->where('nombres', 'like', "%{$colaborador}%")
                    ->orWhere('cedula', 'like', "%{$colaborador}%")
                    ->orWhere('tripulacion', 'like', "%{$colaborador}%")
            ))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('vehiculo_inspecciones_5s as inspecciones')
                ->whereColumn('inspecciones.modulacion_item_id', 'modulacion_items.id'))
            ->count();

        $realizadas = (clone $inspeccionesQuery)
            ->with('criterios.responsable')
            ->orderByDesc('fecha')
            ->orderBy('placa')
            ->get()
            ->map(fn (VehiculoInspeccion5s $i) => [
                'id'                  => $i->id,
                'modulacion_item_id'  => $i->modulacion_item_id,
                'placa'               => $i->placa,
                'fecha'               => $i->fecha->format('Y-m-d'),
                'centro'              => $i->centro,
                'colaborador_nombres' => $i->colaborador_nombres,
                'colaborador_rescate_nombres' => $i->colaborador_rescate_nombres,
                'diligenciada_por'    => $i->criterios
                    ->first(fn ($criterio) => $criterio->responsable?->name !== null)
                    ?->responsable?->name,
                'puntaje'             => $i->puntaje(),
                'porcentaje'          => $i->porcentaje(),
                'estado'              => 'realizada',
            ]);

        $pendientesQuery = ModulacionItem::query()
            ->with('modulacion')
            ->whereHas('modulacion', fn ($query) => $query
                ->whereDate('fecha', '>=', $fechaDesde)
                ->whereDate('fecha', '<=', $fechaHasta)
                ->when(
                    in_array($centro, self::CENTROS, true),
                    fn ($query) => $query->where('centro', $centro)
                ))
            ->when($placa !== '', fn ($query) => $query->where('placa', 'like', "%{$placa}%"))
            ->when($colaborador !== '', fn ($query) => $query->where(
                fn ($subquery) => $subquery
                    ->where('nombres', 'like', "%{$colaborador}%")
                    ->orWhere('cedula', 'like', "%{$colaborador}%")
                    ->orWhere('tripulacion', 'like', "%{$colaborador}%")
            ))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('vehiculo_inspecciones_5s as inspecciones')
                ->whereColumn('inspecciones.modulacion_item_id', 'modulacion_items.id'));

        $pendientes = $pendientesQuery
            ->get()
            ->sortByDesc(fn (ModulacionItem $item) => $item->modulacion?->fecha)
            ->sortBy('placa')
            ->values()
            ->map(function (ModulacionItem $item) use ($fechaDesde): array {
                $fechaModulacion = $item->modulacion?->fecha;
                $fechaFila = is_string($fechaModulacion)
                    ? substr($fechaModulacion, 0, 10)
                    : ($fechaModulacion?->format('Y-m-d') ?? $fechaDesde);

                return [
                    'id'                  => null,
                    'modulacion_item_id'  => $item->id,
                    'placa'               => strtoupper(trim($item->placa)),
                    'fecha'               => $fechaFila,
                    'centro'              => $item->modulacion?->centro ?? '',
                    'colaborador_nombres' => trim((string) ($item->nombres ?? '')),
                    'colaborador_rescate_nombres' => null,
                    'diligenciada_por'    => null,
                    'puntaje'             => null,
                    'porcentaje'          => null,
                    'estado'              => 'pendiente',
                ];
            });

        $filas = match ($estado) {
            'realizadas' => $realizadas,
            'pendientes' => $pendientes,
            default => $realizadas->concat($pendientes),
        };

        $filas = $filas
            ->sort(function (array $a, array $b): int {
                $porFecha = strcmp($b['fecha'], $a['fecha']);
                if ($porFecha !== 0) {
                    return $porFecha;
                }

                $porPlaca = strcmp($a['placa'], $b['placa']);
                if ($porPlaca !== 0) {
                    return $porPlaca;
                }

                $ordenEstado = ['realizada' => 0, 'pendiente' => 1];

                return $ordenEstado[$a['estado']] <=> $ordenEstado[$b['estado']];
            })
            ->values();

        $paginaActual = max(1, $request->integer('page', 1));
        $porPagina = 25;
        $inspecciones = new LengthAwarePaginator(
            $filas->forPage($paginaActual, $porPagina)->values(),
            $filas->count(),
            $porPagina,
            $paginaActual,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return Inertia::render('flota/inspecciones-5s/historial', [
            'inspecciones' => $inspecciones,
            'resumen' => [
                'realizadas' => $inspeccionesRealizadas,
                'faltantes' => $inspeccionesFaltantes,
            ],
            'filters'      => compact('fechaDesde', 'fechaHasta', 'placa', 'centro', 'colaborador', 'estado'),
            'hoy'          => $hoy,
        ]);
    }

    // ── Helpers privados: usuario y permisos ──────────────────────────────────

    private function colaboradorDelUsuario(Request $request): ?Colaborador
    {
        return $request->user()?->colaborador;
    }

    private function colaboradorObligatorio(Request $request): Colaborador
    {
        return tap(
            $this->colaboradorDelUsuario($request),
            fn (?Colaborador $c) => abort_unless((bool) $c, 403, 'Tu usuario no tiene un colaborador asociado.')
        );
    }

    private function autorizarDiligenciamiento(Colaborador $colaborador): void
    {
        abort_unless(
            $this->esConductor($colaborador),
            403,
            'Solo el colaborador con cargo de conductor puede diligenciar la inspección 5S.'
        );
    }

    private function esConductor(Colaborador $colaborador): bool
    {
        return str_contains(mb_strtoupper(trim((string) $colaborador->cargo), 'UTF-8'), 'CONDUCTOR');
    }

    private function autorizarEdicion(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): void {
        abort_unless(
            $this->usuarioPuedeEditar($request, $servicio, $inspeccion),
            403,
            'Solo el conductor asignado puede editar esta inspección el mismo día; Flota/Administrador puede editarla cualquier día.'
        );
    }

    private function usuarioPuedeEditar(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): bool {
        if ($this->esGestion($request)) {
            return true;
        }

        $colaborador = $this->colaboradorDelUsuario($request);

        return $colaborador
            && $this->esConductor($colaborador)
            && $inspeccion->fecha->format('Y-m-d') === $this->hoy()
            && $this->participaEnInspeccion($request, $servicio, $inspeccion);
    }

    private function esGestion(Request $request): bool
    {
        return collect(self::ROLES_GESTION)
            ->contains(fn (string $rol) => (bool) $request->user()?->hasRole($rol));
    }

    private function participaEnInspeccion(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): bool {
        $colaborador = $this->colaboradorDelUsuario($request);
        $item        = $inspeccion->modulacionItem;

        return $colaborador
            && $item
            && $servicio->colaboradorEstaEnItem(
                $item,
                $colaborador->id,
                trim((string) $colaborador->cedula)
            );
    }

    private function autorizarAsignacion(
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        int $itemId,
        string $fecha
    ): void {
        abort_unless(
            $servicio->validarAcceso($colaborador, $itemId, $fecha),
            403,
            'No tienes asignado este vehículo en la planeación de la fecha indicada.'
        );
    }

    // ── Helpers privados: datos ───────────────────────────────────────────────

    private function vehiculosConEstado(
        Request $request,
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        ?string $fecha,
        string $hoy
    ): Collection {
        // Marca la jornada como vencida si pasó el día sin inspección
        return collect($servicio->vehiculosDelColaborador($colaborador, $fecha, $hoy))
            ->map(fn (array $v) => [
                ...$v,
                'jornada_vencida' => ! $v['inspeccion_completada'] && $v['fecha'] < $hoy,
                'puede_diligenciar' => $this->esConductor($colaborador) && $v['fecha'] === $hoy,
                'puede_editar' => $v['inspeccion_id'] !== null && (
                    $this->esGestion($request)
                    || ($this->esConductor($colaborador) && $v['fecha'] === $hoy)
                ),
            ])
            ->values();
    }

    private function formulario(
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        int $itemId,
        string $fecha,
        string $responsableNombre
    ): Response|RedirectResponse {
        $this->autorizarAsignacion($servicio, $colaborador, $itemId, $fecha);

        $datos = $servicio->datosFormulario($itemId, $fecha);
        abort_unless((bool) $datos, 404, 'No se encontró el item de planeación.');

        // Si la inspección ya existe, se redirige al detalle
        return match ((bool) $datos['inspeccion']) {
            true  => redirect()->route('flota.inspecciones-5s.show', $datos['inspeccion']->id),
            false => Inertia::render('flota/inspecciones-5s/create', [
                ...collect($datos)->only([
                    'placa',
                    'placa_adicional',
                    'centro',
                    'tripulantes',
                    'modulacion_id',
                ]),
                'modulacion_item_id' => $itemId,
                'fecha'              => $fecha,
                'responsable_nombre' => $responsableNombre,
                'kilometraje_actual' => null,
                'kilometraje_requerido' => true,
                'firma_conductor_url' => null,
                'nombre_firma_conductor' => $responsableNombre,
                'puede_firmar_conductor' => true,
                'firma_flota_url' => null,
                'nombre_firma_flota' => '',
                'puede_firmar_flota' => false,
                'es_colaborador' => true,
                'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            ]),
        };
    }

    private function formularioGestionPendiente(
        Request $request,
        InspeccionService5s $servicio,
        int $itemId,
        string $fecha,
        bool $soloLectura = false
    ): Response|RedirectResponse {
        $datos = $servicio->datosFormulario($itemId, $fecha);
        abort_unless((bool) $datos, 404, 'No se encontró la jornada indicada.');

        if ($datos['inspeccion']) {
            return redirect()->route('flota.inspecciones-5s.show', $datos['inspeccion']->id);
        }

        $responsable = collect($datos['tripulantes'])->first();

        return Inertia::render('flota/inspecciones-5s/create', [
            ...collect($datos)->only([
                'placa',
                'placa_adicional',
                'centro',
                'tripulantes',
                'modulacion_id',
                'modulacion_item_id',
                'fecha',
            ]),
            'criterios' => [],
            'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            'evidencias_existentes' => [],
            'observaciones_generales' => '',
            'responsable_nombre' => $responsable['nombres'] ?? 'Sin colaborador asignado',
            'responsable_cedula' => $responsable['cedula'] ?? null,
            'kilometraje_actual' => null,
            'kilometraje_requerido' => false,
            'conductores_rescate' => $this->conductoresDisponiblesRescate(),
            'conductor_rescate_id' => null,
            'conductor_rescate_nombre' => null,
            'firma_conductor_url' => null,
            'nombre_firma_conductor' => $responsable['nombres'] ?? '',
            'puede_firmar_conductor' => false,
            'firma_flota_url' => null,
            'nombre_firma_flota' => $soloLectura ? '' : $request->user()->name,
            'puede_firmar_flota' => ! $soloLectura,
            'es_colaborador' => false,
            'solo_lectura' => $soloLectura,
            'inspeccion_pendiente' => $soloLectura,
            'puede_ver_historial' => true,
        ]);
    }

    // Una sola inspección por vehículo, fecha y centro
    private function evitarDuplicado(string $placa, string $fecha, string $centro): void
    {
        throw_if(
            VehiculoInspeccion5s::where(compact('placa', 'fecha', 'centro'))->exists(),
            ValidationException::withMessages([
                'placa' => "Ya existe una inspección 5S registrada para el vehículo {$placa} en esta jornada.",
            ])
        );
    }

    private function validarKilometraje(
        string $placa,
        string $fecha,
        int $kilometraje,
        ?int $inspeccionId = null
    ): void {
        $inspeccionesDelVehiculo = VehiculoInspeccion5s::query()
            ->where('placa', Str::upper(trim($placa)))
            ->whereNotNull('kilometraje_actual')
            ->when(
                $inspeccionId !== null,
                fn ($query) => $query->where('id', '!=', $inspeccionId)
            );

        $anterior = (clone $inspeccionesDelVehiculo)
            ->where('fecha', '<', $fecha)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->first(['fecha', 'kilometraje_actual']);

        if ($anterior && $kilometraje < $anterior->kilometraje_actual) {
            throw ValidationException::withMessages([
                'kilometraje_actual' => "El kilometraje no puede ser menor al último valor registrado para este vehículo ({$anterior->kilometraje_actual} km).",
            ]);
        }

        $siguiente = (clone $inspeccionesDelVehiculo)
            ->where('fecha', '>', $fecha)
            ->orderBy('fecha')
            ->orderBy('id')
            ->first(['fecha', 'kilometraje_actual']);

        if ($siguiente && $kilometraje > $siguiente->kilometraje_actual) {
            throw ValidationException::withMessages([
                'kilometraje_actual' => "El kilometraje no puede superar el siguiente valor registrado para este vehículo ({$siguiente->kilometraje_actual} km).",
            ]);
        }
    }

    private function guardarEvidencias(Request $request, string $placa): ?array
    {
        return collect($request->file('evidencias', []))
            ->map(fn (UploadedFile $archivo) => $archivo->store("flota/inspecciones-5s/{$placa}", 'public'))
            ->values()
            ->all() ?: null;
    }

    private function guardarFirma(UploadedFile $firma, string $placa): string
    {
        return $firma->store("flota/inspecciones-5s/{$placa}/firmas", 'public');
    }

    // ── Helpers privados: validación ──────────────────────────────────────────

    private function guardarCriterios(VehiculoInspeccion5s $inspeccion, array $criterios): void
    {
        foreach (VehiculoInspeccion5s::criterioKeys() as $criterio) {
            $resultado = (bool) $criterios[$criterio]['resultado'];
            $accionCorrectiva = trim((string) ($criterios[$criterio]['accion_correctiva'] ?? ''));

            if (! $resultado && $accionCorrectiva === '') {
                $accionCorrectiva = (string) ($inspeccion->criterios
                    ->firstWhere('criterio', $criterio)?->accion_correctiva ?? '');
            }

            $inspeccion->criterios()->updateOrCreate(
                ['criterio' => $criterio],
                [
                    'resultado' => $resultado,
                    'accion_correctiva' => $resultado ? null : $accionCorrectiva,
                    'responsable_id' => Auth::id(),
                ]
            );
        }
    }

    private function actualizarCriterios(VehiculoInspeccion5s $inspeccion, array $criterios): void
    {
        foreach ($criterios as $criterio => $datos) {
            $criterioExistente = $inspeccion->criterios->firstWhere('criterio', $criterio);
            if (! $criterioExistente || ! is_array($datos)) {
                continue;
            }

            $resultado = array_key_exists('resultado', $datos)
                ? (bool) $datos['resultado']
                : (bool) $criterioExistente->resultado;

            $accionCorrectiva = array_key_exists('accion_correctiva', $datos)
                ? trim((string) ($datos['accion_correctiva'] ?? ''))
                : (string) ($criterioExistente->accion_correctiva ?? '');

            if (! $resultado && $accionCorrectiva === '') {
                $accionCorrectiva = (string) ($criterioExistente->accion_correctiva ?? '');
            }

            $accionCorrectiva = $resultado || $accionCorrectiva === '' ? null : $accionCorrectiva;

            if ($resultado === (bool) $criterioExistente->resultado
                && $accionCorrectiva === $criterioExistente->accion_correctiva) {
                continue;
            }

            $criterioExistente->update([
                'resultado' => $resultado,
                'accion_correctiva' => $accionCorrectiva,
                'responsable_id' => Auth::id(),
            ]);
        }
    }

    private function reglas(
        Request $request,
        bool $edicion = false,
        array $evidenciasExistentes = [],
        bool $esGestion = false,
        ?VehiculoInspeccion5s $inspeccion = null
    ): array
    {
        $criterios = VehiculoInspeccion5s::criterioKeys();
        $reglasKilometraje = $edicion
            ? ['sometimes', 'nullable', 'integer', 'min:0']
            : ($esGestion ? ['nullable', 'integer', 'min:0'] : ['required', 'integer', 'min:0']);

        $evidenciasSolicitadas = $request->input('evidencias_eliminar', []);
        $evidenciasSolicitadas = is_array($evidenciasSolicitadas)
            ? array_filter($evidenciasSolicitadas, 'is_string')
            : [];
        $evidenciasRestantes = count(array_diff($evidenciasExistentes, $evidenciasSolicitadas));
        $reglas = [
            'criterios' => [
                ...($edicion ? ['sometimes'] : ['required']),
                'array:'.implode(',', $criterios),
            ],
            'kilometraje_actual' => $reglasKilometraje,
            'observaciones_generales' => ['nullable', 'string', 'max:2000'],
            'evidencias' => ['nullable', 'array', 'max:'.max(0, 5 - $evidenciasRestantes)],
            'evidencias.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'evidencias_eliminar' => ['nullable', 'array'],
            'evidencias_eliminar.*' => ['required', 'string', 'distinct', Rule::in($evidenciasExistentes)],
        ];

        $reglas['conductor_rescate_id'] = $esGestion
            ? [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($inspeccion): void {
                    if (
                        $value !== null
                        && ! $this->conductorRescateEsValido((int) $value, $inspeccion)
                    ) {
                        $fail('Selecciona un conductor activo válido para el rescate.');
                    }
                },
            ]
            : ['prohibited'];

        if (! $edicion) {
            $reglas += [
                'modulacion_id' => ['required', 'integer', 'exists:modulaciones,id'],
                'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
                'fecha' => ['required', 'date_format:Y-m-d'],
            ];

            if ($esGestion) {
                $reglas['firma_conductor'] = ['prohibited'];
                $reglas['firma_flota'] = ['required', 'image', 'mimes:png', 'max:2048'];
            } else {
                $reglas['firma_conductor'] = ['required', 'image', 'mimes:png', 'max:2048'];
                $reglas['firma_flota'] = ['prohibited'];
            }
        } elseif ($esGestion) {
            $reglas['firma_conductor'] = ['prohibited'];
            $reglas['firma_flota'] = $this->puedeEditarFirma(
                $inspeccion?->firma_flota_path,
                $inspeccion?->firma_flota_user_id,
                (int) $request->user()->id,
            )
                ? ['nullable', 'image', 'mimes:png', 'max:2048']
                : ['prohibited'];
        } else {
            $reglas['firma_conductor'] = $this->puedeEditarFirmaConductor($request, $inspeccion)
                ? ['nullable', 'image', 'mimes:png', 'max:2048']
                : ['prohibited'];
            $reglas['firma_flota'] = ['prohibited'];
        }

        foreach ($criterios as $criterio) {
            $reglas["criterios.{$criterio}"] = [
                ...($edicion ? ['sometimes'] : ['required']),
                'array:resultado,accion_correctiva',
            ];
            $reglas["criterios.{$criterio}.resultado"] = $edicion
                ? ['sometimes', 'boolean']
                : ['required', 'boolean'];

            $accionExistenteEnBd = $edicion && $inspeccion
                ? (string) ($inspeccion->criterios->firstWhere('criterio', $criterio)?->accion_correctiva ?? '')
                : '';
            $resultadoExistenteEnBd = $edicion && $inspeccion
                ? (bool) ($inspeccion->criterios->firstWhere('criterio', $criterio)?->resultado ?? true)
                : true;

            $reglas["criterios.{$criterio}.accion_correctiva"] = [
                'nullable',
                'string',
                'max:2000',
                Rule::requiredIf(function () use (
                    $request,
                    $criterio,
                    $edicion,
                    $accionExistenteEnBd,
                    $resultadoExistenteEnBd
                ): bool {
                    $datos = $request->input("criterios.{$criterio}", []);
                    if (! is_array($datos)) {
                        return false;
                    }

                    if ($edicion && $datos === []) {
                        return false;
                    }

                    $resultado = array_key_exists('resultado', $datos)
                        ? $request->boolean("criterios.{$criterio}.resultado")
                        : ($edicion ? $resultadoExistenteEnBd : true);

                    if ($resultado) {
                        return false;
                    }

                    $accionCorrectiva = array_key_exists('accion_correctiva', $datos)
                        ? $datos['accion_correctiva']
                        : ($edicion ? $accionExistenteEnBd : '');

                    return trim((string) $accionCorrectiva) === '';
                }),
            ];
        }

        return $reglas;
    }

    private function mensajes(): array
    {
        $mensajes = [
            'kilometraje_actual.required' => 'El kilometraje actual es obligatorio.',
            'kilometraje_actual.integer' => 'El kilometraje debe ser un número entero.',
            'kilometraje_actual.min' => 'El kilometraje no puede ser negativo.',
            'firma_conductor.required' => 'La firma del conductor es obligatoria.',
            'firma_conductor.image' => 'La firma del conductor debe ser una imagen PNG válida.',
            'firma_flota.image' => 'La firma de revisión debe ser una imagen PNG válida.',
        ];

        foreach (VehiculoInspeccion5s::criterioKeys() as $criterio) {
            $mensajes["criterios.{$criterio}.resultado.required"] = 'Debe indicar Sí o No para cada criterio.';
            $mensajes["criterios.{$criterio}.accion_correctiva.required"] =
                'La acción correctiva es obligatoria cuando el resultado es No.';
        }

        return $mensajes;
    }

    // ── Helpers privados: utilidades ──────────────────────────────────────────

    private function hoy(): string
    {
        return now(self::ZONA)->toDateString();
    }

    private function responsableNombre(VehiculoInspeccion5s $inspeccion): string
    {
        return (string) (
            $inspeccion->criterios
                ->first(fn ($criterio) => $criterio->responsable?->name !== null)
                ?->responsable?->name
                ?? $inspeccion->colaborador_nombres
                ?? ''
        );
    }

    /**
     * @return array<int, array{nombres: string, cedula: string, cargo: string}>
     */
    private function tripulantesInspeccion(
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): array {
        $tripulantes = $inspeccion->modulacionItem
            ? $servicio->tripulantesDelItem($inspeccion->modulacionItem)
            : [];
        $nombreRescate = trim((string) $inspeccion->colaborador_rescate_nombres);
        $cedulaRescate = trim((string) $inspeccion->colaborador_rescate_cedula);

        if (
            $nombreRescate !== ''
            && ! collect($tripulantes)->contains(fn (array $tripulante) => (
                $cedulaRescate !== '' && trim($tripulante['cedula']) === $cedulaRescate
            ) || mb_strtolower(trim($tripulante['nombres'])) === mb_strtolower($nombreRescate))
        ) {
            $tripulantes[] = [
                'nombres' => $nombreRescate,
                'cedula' => $cedulaRescate,
                'cargo' => 'Conductor de rescate',
            ];
        }

        return $tripulantes;
    }

    /**
     * @return array<int, array{id: int, nombres: string, cargo: string}>
     */
    private function conductoresDisponiblesRescate(): array
    {
        return Colaborador::query()
            ->where('is_active', true)
            ->whereNotNull('cargo')
            ->orderBy('nombres')
            ->orderBy('apellidos')
            ->get(['id', 'nombres', 'apellidos', 'cargo'])
            ->filter(fn (Colaborador $colaborador) => $this->esConductor($colaborador))
            ->map(fn (Colaborador $colaborador) => [
                'id' => $colaborador->id,
                'nombres' => $this->nombreCompleto($colaborador),
                'cargo' => $colaborador->cargo,
            ])
            ->values()
            ->all();
    }

    private function conductorRescateEsValido(
        int $colaboradorId,
        ?VehiculoInspeccion5s $inspeccion = null
    ): bool {
        if ($inspeccion && (int) $inspeccion->colaborador_rescate_id === $colaboradorId) {
            return true;
        }

        $colaborador = Colaborador::query()
            ->where('is_active', true)
            ->find($colaboradorId);

        return $colaborador !== null && $this->esConductor($colaborador);
    }

    private function conductorRescateSeleccionado(mixed $colaboradorId): ?Colaborador
    {
        return $colaboradorId === null
            ? null
            : Colaborador::query()->findOrFail((int) $colaboradorId);
    }

    private function datosFormularioInspeccion(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion,
        bool $soloLectura = false
    ): array {
        $usuarioId = (int) $request->user()->id;
        $esGestion = $this->esGestion($request);
        $inspeccion->loadMissing('evaluacionesConductores');
        $puedeFirmarFlota = ! $soloLectura
            && $esGestion
            && $this->puedeEditarFirma(
                $inspeccion->firma_flota_path,
                $inspeccion->firma_flota_user_id,
                $usuarioId,
            );
        $puedeFirmarConductor = ! $soloLectura
            && ! $esGestion
            && $this->puedeEditarFirmaConductor($request, $inspeccion);

        return [
            'inspeccion_id' => $inspeccion->id,
            'modulacion_id' => $inspeccion->modulacion_id,
            'modulacion_item_id' => $inspeccion->modulacion_item_id,
            'placa' => $inspeccion->placa,
            'placa_adicional' => $inspeccion->modulacionItem?->placa_adicional,
            'centro' => $inspeccion->centro,
            'fecha' => $inspeccion->fecha->format('Y-m-d'),
            'tripulantes' => $this->tripulantesInspeccion($servicio, $inspeccion),
            ...($esGestion ? ['conductores_rescate' => $this->conductoresDisponiblesRescate()] : []),
            'conductor_rescate_id' => $inspeccion->colaborador_rescate_id,
            'conductor_rescate_nombre' => $inspeccion->colaborador_rescate_nombres,
            'criterios' => $inspeccion->criterios->keyBy('criterio')
                ->map(fn ($criterio) => [
                    'resultado' => (bool) $criterio->resultado,
                    'accion_correctiva' => $criterio->accion_correctiva ?? '',
                ])
                ->all(),
            'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            'evidencias_existentes' => collect($inspeccion->evidencias ?? [])
                ->map(fn (string $path) => [
                    'path' => $path,
                    'url' => Storage::url($path),
                ])
                ->values()
                ->all(),
            'responsable_nombre' => $this->responsableNombre($inspeccion),
            'responsable_cedula' => $inspeccion->colaborador_cedula,
            'kilometraje_actual' => $inspeccion->kilometraje_actual,
            'firma_conductor_url' => $inspeccion->firma_conductor_path
                ? Storage::url($inspeccion->firma_conductor_path)
                : null,
            'nombre_firma_conductor' => $inspeccion->nombre_firma_conductor
                ?? ($puedeFirmarConductor ? $request->user()->name : ''),
            'puede_firmar_conductor' => (bool) $puedeFirmarConductor,
            'observaciones_generales' => $inspeccion->observaciones_generales ?? '',
            ...($esGestion ? [
                'firma_flota_url' => $inspeccion->firma_flota_path
                    ? Storage::url($inspeccion->firma_flota_path)
                    : null,
                'nombre_firma_flota' => $inspeccion->nombre_firma_flota
                    ?? ($puedeFirmarFlota ? $request->user()->name : ''),
            ] : []),
            'puede_firmar_flota' => $puedeFirmarFlota,
            'es_colaborador' => ! $esGestion,
            'evaluaciones_conductores' => $esGestion
                ? $inspeccion->evaluacionesConductores
                    ->map(fn (VehiculoInspeccion5sEvaluacionConductor $evaluacion) => [
                        'id' => $evaluacion->id,
                        'colaborador_id' => $evaluacion->colaborador_id,
                        'nombre' => $evaluacion->colaborador_nombres,
                        'puntaje' => $evaluacion->puntaje(),
                        'porcentaje' => $evaluacion->porcentaje(),
                        'criterios' => $evaluacion->criterios,
                    ])
                    ->values()
                    ->all()
                : [],
            'solo_lectura' => $soloLectura,
            // Gestión no tiene obligación de registrar el kilometraje.
            'kilometraje_requerido' => ! $this->esGestion($request),
        ];
    }

    private function puedeEditarFirma(?string $firmaPath, int|string|null $firmanteId, int $usuarioId): bool
    {
        return $firmaPath === null
            || ($firmanteId !== null && (int) $firmanteId === $usuarioId);
    }

    private function puedeEditarFirmaConductor(
        Request $request,
        ?VehiculoInspeccion5s $inspeccion
    ): bool {
        $colaborador = $this->colaboradorDelUsuario($request);

        return $inspeccion !== null
            && $colaborador !== null
            && (int) $inspeccion->colaborador_id === (int) $colaborador->id
            && $this->puedeEditarFirma(
                $inspeccion->firma_conductor_path,
                $inspeccion->firma_conductor_user_id,
                (int) $request->user()->id,
            );
    }

    private function nombreCompleto(Colaborador $colaborador): string
    {
        return trim("{$colaborador->nombres} {$colaborador->apellidos}");
    }

    // Retorna la fecha si tiene formato Y-m-d; en caso contrario, hoy en Colombia
    private function fechaValida(?string $fecha): string
    {
        return ($fecha && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) ? $fecha : $this->hoy();
    }
}