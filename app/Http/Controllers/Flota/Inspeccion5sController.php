<?php

namespace App\Http\Controllers\Flota;

use App\Exports\Flota\Inspeccion5sExport;
use App\Http\Controllers\Controller;
use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoInspeccion5sAsignacion;
use App\Models\Flota\VehiculoInspeccion5sCriterio;
use App\Models\Flota\VehiculoInspeccion5sEvaluacion;
use App\Models\Flota\VehiculoInspeccion5sRespuesta;
use App\Models\Flota\VehiculoInspeccion5sEvidencia;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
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
    private const FECHA_MINIMA_HISTORIAL = '2026-12-18';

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
        $validated = $request->validate([
            'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoy()],
        ]);
        $fecha = $validated['fecha'];

        // Solo se puede diligenciar el día correspondiente
        return match ($fecha === $this->hoy()) {
            false => redirect()
                ->route('flota.inspecciones-5s.index')
                ->with('error', 'La inspección 5S solo puede diligenciarse el mismo día de la jornada.'),
            true  => $this->formulario(
                $servicio,
                $colaborador,
                (int) $validated['modulacion_item_id'],
                $fecha,
                (string) $request->user()->name
            ),
        };
    }

    public function createRescateGestion(
        Request $request,
        InspeccionService5s $servicio,
        int $colaboradorId,
        int $modulacionItemId
    ): Response|RedirectResponse {
        abort_unless($this->esGestion($request), 403);

        $rescate = Colaborador::query()
            ->where('is_active', true)
            ->findOrFail($colaboradorId);
        abort_unless($this->esConductor($rescate), 404);

        $item = ModulacionItem::with('modulacion')->findOrFail($modulacionItemId);
        abort_unless($item->modulacion !== null, 404);
        $fecha = substr((string) $item->modulacion->fecha, 0, 10);
        abort_unless(
            $fecha <= $this->hoy(),
            404,
            'La jornada no está habilitada para diligenciar una inspección de rescate.'
        );
        abort_unless(
            filled(trim((string) ($item->doc_tras ?? ''))),
            404,
            'La jornada no tiene Documento de Transporte registrado.'
        );

        $datos = $servicio->datosFormulario($modulacionItemId, $fecha, (int) $rescate->id);
        abort_unless((bool) $datos, 404);

        $asignacionExistente = $datos['inspeccion']?->asignaciones()
            ->where('colaborador_id', $rescate->id)
            ->whereNull('reemplazado_en')
            ->with('evaluacion.evidencias')
            ->latest('asignado_en')
            ->first();

        if ($asignacionExistente?->evaluacion) {
            $estadoEvaluacion = mb_strtolower(
                trim((string) $asignacionExistente->evaluacion->estado),
                'UTF-8'
            );
            abort_unless(
                $estadoEvaluacion !== 'no_aplica',
                409,
                'Este rescate ya fue marcado como no aplicable para el vehículo.'
            );
            if ($estadoEvaluacion === 'realizada'
                && $asignacionExistente->evaluacion->evidencias->isNotEmpty()) {
                return redirect()->route('flota.inspecciones-5s.asignaciones.edit', [
                    $datos['inspeccion']->id,
                    $asignacionExistente->id,
                ]);
            }

            return redirect()->route('flota.inspecciones-5s.asignaciones.edit', [
                $datos['inspeccion']->id,
                $asignacionExistente->id,
            ]);
        }

        $nombre = $rescate->nombre_completo;

        return Inertia::render('flota/inspecciones-5s/create', [
            ...collect($datos)->only([
                'placa',
                'placa_adicional',
                'centro',
                'modulacion_id',
                'modulacion_item_id',
                'fecha',
            ]),
            'tripulantes' => [[
                'nombres' => $nombre,
                'cedula' => $rescate->cedula,
                'cargo' => $rescate->cargo,
            ]],
            'conductor_rescate_id' => (int) $rescate->id,
            'criterios' => [],
            'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            'evidencias_existentes' => [],
            'observaciones_generales' => '',
            'responsable_nombre' => $nombre,
            'responsable_cedula' => $rescate->cedula,
            'kilometraje_actual' => null,
            'kilometraje_anterior' => $datos['kilometraje_anterior'] ?? null,
            'kilometraje_requerido' => false,
            'firma_conductor_url' => null,
            'nombre_firma_conductor' => $nombre,
            'puede_firmar_conductor' => false,
            'firma_flota_url' => null,
            'nombre_firma_flota' => $request->user()->name,
            'puede_firmar_flota' => true,
            'es_colaborador' => false,
            'puede_ver_historial' => true,
        ]);
    }

    public function asignarRescateManual(Request $request, InspeccionService5s $servicio): RedirectResponse
    {
        abort_unless($this->esGestion($request), 403);

        $validated = $request->validate([
            'conductor_rescate_id' => ['required', 'integer', 'exists:colaboradores,id'],
            'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
        ]);

        $rescate = Colaborador::query()
            ->where('is_active', true)
            ->findOrFail($validated['conductor_rescate_id']);
        abort_unless($this->esConductor($rescate), 422);

        $item = ModulacionItem::with('modulacion')->findOrFail($validated['modulacion_item_id']);
        $fecha = substr((string) $item->modulacion?->fecha, 0, 10);
        abort_unless($item->modulacion !== null && $fecha !== '' && $fecha <= $this->hoy(), 422);
        abort_unless(filled(trim((string) ($item->doc_tras ?? ''))), 422);

        $datos = $servicio->datosFormulario((int) $item->id, $fecha, (int) $rescate->id);
        abort_unless((bool) $datos, 404);

        $usuarioId = (int) $request->user()->id;
        $conductoresObligadosIds = $this->idsConductoresPlanificados($item);
        DB::transaction(function () use ($item, $datos, $rescate, $usuarioId, $conductoresObligadosIds): void {
            $inspeccion = VehiculoInspeccion5s::query()
                ->where('modulacion_item_id', $item->id)
                ->lockForUpdate()
                ->first();

            if (! $inspeccion) {
                $inspeccion = VehiculoInspeccion5s::create([
                    'modulacion_id' => $item->modulacion_id,
                    'modulacion_item_id' => $item->id,
                    'vehiculo_id' => $datos['vehiculo_id'],
                    'fecha' => $datos['fecha'],
                    'fecha_hora' => now(),
                    'centro' => $datos['centro'],
                    'colaborador_id' => $item->colaborador_id,
                    'estado' => 'borrador',
                ]);
            }

            $ahora = now();
            foreach ($conductoresObligadosIds as $conductorId) {
                $asignacionOriginal = $inspeccion->asignaciones()
                    ->where('colaborador_id', $conductorId)
                    ->where('tipo', 'original')
                    ->latest('asignado_en')
                    ->first();
                if (! $asignacionOriginal) {
                    $asignacionOriginal = $inspeccion->asignaciones()->create([
                        'colaborador_id' => $conductorId,
                        'tipo' => 'original',
                        'asignado_en' => $ahora,
                    ]);
                }
                $asignacionOriginal->evaluacion()->firstOrCreate([], ['estado' => 'pendiente']);
            }

            foreach ($inspeccion->asignaciones()->where('tipo', 'original')->whereNull('reemplazado_en')->get() as $original) {
                $original->update(['reemplazado_en' => $ahora]);
                $original->evaluacion?->update([
                    'estado' => 'no_aplica',
                    'fecha_realizacion' => null,
                    'realizado_por_colaborador_id' => null,
                ]);
            }

            $asignacionRescate = $inspeccion->asignaciones()
                ->where('colaborador_id', $rescate->id)
                ->whereNull('reemplazado_en')
                ->latest('asignado_en')
                ->first();

            if (! $asignacionRescate) {
                $asignacionRescate = $inspeccion->asignaciones()->create([
                    'colaborador_id' => $rescate->id,
                    'tipo' => 'rescate',
                    'asignado_en' => $ahora,
                    'asignado_por' => $usuarioId,
                ]);
            }

            $asignacionRescate->evaluacion()->firstOrCreate([], ['estado' => 'pendiente']);
        });

        return redirect()
            ->route('flota.inspecciones-5s.historial')
            ->with('success', "Conductor de rescate {$rescate->nombre_completo} asignado correctamente.");
    }

    // ── Editar inspección ─────────────────────────────────────────────────────

    public function edit(
        Request $request,
        InspeccionService5s $servicio,
        int $id,
        ?int $asignacionId = null
    ): Response
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'respuestas.criterio',
            'modulacionItem',
            'vehiculo',
            'colaborador.user',
        ])->findOrFail($id);
        if (! $this->esGestion($request) && $asignacionId === null) {
            $asignacionId = $this->asignacionPropiaId($request, $inspeccion);
        }
        $asignacion = $this->asignacionEvaluacion($inspeccion, $asignacionId);

        $this->autorizarEdicion($request, $servicio, $inspeccion, $asignacion);

        return Inertia::render(
            'flota/inspecciones-5s/create',
            $this->datosFormularioInspeccion($request, $servicio, $inspeccion, asignacion: $asignacion)
        );
    }

    public function showPendiente(Request $request, InspeccionService5s $servicio, int $modulacionItemId): Response|RedirectResponse
    {
        $fecha = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
        ])['fecha'];

        $colaborador = $this->colaboradorDelUsuario($request);
        abort_unless(
            $this->esGestion($request)
                || ($colaborador !== null
                    && $servicio->puedeAccederComoRescate($colaborador, $modulacionItemId, $fecha)),
            403,
            'Solo el personal de Flota, Administradores o el conductor de rescate autorizado pueden consultar esta jornada pendiente.'
        );

        return $this->formularioGestionPendiente($request, $servicio, $modulacionItemId, $fecha, true);
    }

    // ── Actualizar inspección ─────────────────────────────────────────────────

    public function update(
        Request $request,
        InspeccionService5s $servicio,
        int $id,
        ?int $asignacionId = null
    ): RedirectResponse
    {
        $inspeccion = VehiculoInspeccion5s::with('respuestas.criterio')->findOrFail($id);
        if (! $this->esGestion($request) && $asignacionId === null) {
            $asignacionId = $this->asignacionPropiaId($request, $inspeccion);
        }
        $asignacion = $this->asignacionEvaluacion($inspeccion, $asignacionId);
        $evaluacion = $asignacion?->evaluacion ?? $this->evaluacionActual($inspeccion);
        $this->autorizarEdicion($request, $servicio, $inspeccion, $asignacion);
        $esGestion = $this->esGestion($request);
        $validated = $request->validate(
            $this->reglas(
                $request,
                true,
                $evaluacion
                    ? $evaluacion->evidencias()->pluck('archivo_path')->all()
                    : array_values($inspeccion->evidencias ?? []),
                $esGestion,
                $inspeccion,
                $asignacion
            ),
            $this->mensajes()
        );

        // array_key_exists distingue entre una clave ausente y una enviada como null.
        $kilometrajeFueEnviado = array_key_exists('kilometraje_actual', $validated);
        $kilometrajeNuevo      = $validated['kilometraje_actual'] ?? null;
        $segundaJornadaFueEnviada = array_key_exists('kilometraje_segunda_jornada', $validated);
        $segundaJornadaNueva = $validated['kilometraje_segunda_jornada'] ?? null;

        if ($kilometrajeNuevo !== null) {
            $this->validarKilometraje(
                $servicio,
                (int) $inspeccion->vehiculo_id,
                $inspeccion->fecha->toDateString(),
                (int) $kilometrajeNuevo,
                $inspeccion->id
            );
        }
        if ($segundaJornadaNueva !== null) {
            $kilometrajeInicial = $kilometrajeNuevo
                ?? $evaluacion?->kilometraje_actual
                ?? $inspeccion->kilometraje_actual;
            if ($kilometrajeInicial !== null && $segundaJornadaNueva < (int) $kilometrajeInicial) {
                throw ValidationException::withMessages([
                    'kilometraje_segunda_jornada' => 'El kilometraje de la segunda jornada no puede ser menor al kilometraje inicial.',
                ]);
            }
        }

        $evidenciasOriginales = $evaluacion
            ? $evaluacion->evidencias()->pluck('archivo_path')
            : $inspeccion->evidenciasRelativas->pluck('archivo_path');
        $evidenciasOriginales = $evidenciasOriginales
            ->filter()
            ->values()
            ->all();
        $evidenciasAEliminar = $validated['evidencias_eliminar'] ?? [];
        $evidencias = array_values(array_diff($evidenciasOriginales, $evidenciasAEliminar));
        $evidenciasSubidas = [];
        $firmaConductorPath = null;
        $firmaFlotaPath = null;
        try {
        if ($request->hasFile('evidencias')) {
            $evidenciasSubidas = $this->guardarEvidencias($request, $inspeccion->placa);
            $evidencias = array_merge($evidencias, array_column($evidenciasSubidas, 'path'));
        }

        $actualizacion = [];
        $actualizacionEvaluacion = [];

        if (array_key_exists('observaciones_generales', $validated)) {
            if ($evaluacion) {
                $actualizacionEvaluacion['observaciones'] = $validated['observaciones_generales'];
            } else {
                $actualizacion['observaciones_generales'] = $validated['observaciones_generales'];
            }
        }

        $firmasAnterioresAEliminar = [];

        if ($request->hasFile('firma_conductor')) {
            $firmaAnterior = $evaluacion?->firma_conductor ?? $inspeccion->firma_conductor;
            if ($firmaAnterior) {
                $firmasAnterioresAEliminar[] = $firmaAnterior;
            }

            $firmaConductorPath = $this->guardarFirma($request->file('firma_conductor'), $inspeccion->placa, 'firma_conductor');
            $firmaActualizada = [
                'firma_conductor' => $firmaConductorPath,
                'firmado_conductor_at' => now(),
            ];
            if ($evaluacion) {
                $actualizacionEvaluacion += $firmaActualizada;
            } else {
                $actualizacion += $firmaActualizada;
            }
        }

        if ($request->hasFile('firma_flota')) {
            $firmaAnterior = $evaluacion?->firma_flota ?? $inspeccion->firma_flota;
            if ($firmaAnterior) {
                $firmasAnterioresAEliminar[] = $firmaAnterior;
            }

            $firmaFlotaPath = $this->guardarFirma($request->file('firma_flota'), $inspeccion->placa, 'firma_flota');
            $firmaActualizada = [
                'firma_flota' => $firmaFlotaPath,
                'usuario_flota_id' => $request->user()->id,
                'firmado_flota_at' => now(),
            ];
            if ($evaluacion) {
                $actualizacionEvaluacion += $firmaActualizada;
            } else {
                $actualizacion += $firmaActualizada + ['estado' => 'validada'];
            }
        }

            DB::transaction(function () use (
                $request,
                $inspeccion,
                $evaluacion,
                $validated,
                $actualizacion,
                $actualizacionEvaluacion,
                $kilometrajeFueEnviado,
                $kilometrajeNuevo,
                $segundaJornadaFueEnviada,
                $segundaJornadaNueva,
                $evidenciasAEliminar,
                $evidenciasOriginales,
                $evidenciasSubidas,
                $evidencias,
                $esGestion,
                $asignacion
            ): void {
            $evaluacionObjetivo = $evaluacion;

            if ($kilometrajeFueEnviado) {
                if ($evaluacionObjetivo) {
                    $actualizacionEvaluacion['kilometraje_actual'] = $kilometrajeNuevo;
                } else {
                    $actualizacion['kilometraje_actual'] = $kilometrajeNuevo;
                }
            }
            if ($segundaJornadaFueEnviada && $evaluacionObjetivo) {
                $actualizacionEvaluacion['kilometraje_segunda_jornada'] = $segundaJornadaNueva;
            }

            if ($actualizacion !== []) {
                $inspeccion->update($actualizacion);
            }
            if ($evaluacionObjetivo && $actualizacionEvaluacion !== []) {
                $evaluacionObjetivo->update($actualizacionEvaluacion);
            }

            if ($evidenciasAEliminar !== []) {
                ($evaluacionObjetivo?->evidencias() ?? $inspeccion->evidenciasRelativas())
                    ->whereIn('archivo_path', $evidenciasAEliminar)
                    ->delete();
            }

            foreach (array_diff($evidencias, $evidenciasOriginales) as $ruta) {
                $evidenciaSubida = collect($evidenciasSubidas)->firstWhere('path', $ruta);
                if ($evaluacionObjetivo) {
                    $evaluacionObjetivo->evidencias()->firstOrCreate(
                        ['archivo_path' => $ruta],
                        [
                            'inspeccion_id' => $inspeccion->id,
                            'nombre_original' => $evidenciaSubida['nombre_original'] ?? basename($ruta),
                        ]
                    );
                } else {
                    $inspeccion->evidenciasRelativas()->firstOrCreate(
                        ['archivo_path' => $ruta],
                        ['nombre_original' => $evidenciaSubida['nombre_original'] ?? basename($ruta)]
                    );
                }
            }

            $this->actualizarCriterios($inspeccion, $validated['criterios'] ?? [], $evaluacionObjetivo);

            if ($evaluacionObjetivo) {
                $tieneEvidencia = $evaluacionObjetivo->evidencias()->exists();
                $colaboradorRealizadorId = $esGestion
                    ? (int) ($evaluacionObjetivo->asignacion?->colaborador_id
                        ?? $inspeccion->colaborador_id)
                    : (int) ($this->colaboradorDelUsuario($request)?->id
                        ?? $evaluacionObjetivo->asignacion?->colaborador_id
                        ?? $inspeccion->colaborador_id);
                $evaluacionObjetivo->update([
                    'estado' => $tieneEvidencia ? 'realizada' : 'pendiente',
                    'fecha_realizacion' => $tieneEvidencia ? now() : null,
                    'observaciones' => $validated['observaciones_generales'] ?? $evaluacionObjetivo->observaciones,
                    'realizado_por_colaborador_id' => $tieneEvidencia ? $colaboradorRealizadorId : null,
                ]);
            }
            });
        } catch (\Throwable $exception) {
            $rutasNuevas = array_column($evidenciasSubidas, 'path');
            $rutasNuevas = array_values(array_filter([
                ...$rutasNuevas,
                $firmaConductorPath ?? null,
                $firmaFlotaPath ?? null,
            ]));

            if ($rutasNuevas !== [] && ! Storage::disk('public')->delete($rutasNuevas)) {
                Log::warning('No se pudieron limpiar archivos nuevos después de fallar una actualización 5S.', [
                    'inspeccion_id' => $inspeccion->id,
                    'cantidad_archivos' => count($rutasNuevas),
                ]);
            }

            throw $exception;
        }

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

        $rutaDetalle = $asignacion
            ? route('flota.inspecciones-5s.asignaciones.show', [$inspeccion->id, $asignacion->id])
            : route('flota.inspecciones-5s.show', $inspeccion->id);

        return redirect()
            ->to($rutaDetalle)
            ->with('success', "Inspección 5S del vehículo {$inspeccion->placa} actualizada exitosamente.");
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        abort_unless(
            $this->esGestion($request),
            403,
            'Solo el personal de Flota o Administradores pueden eliminar inspecciones.'
        );

        $inspeccion = VehiculoInspeccion5s::with([
            'asignaciones.evaluacion.evidencias',
            'evidenciasRelativas',
        ])->findOrFail($id);

        $archivos = collect([
            ...$inspeccion->evidenciasRelativas->pluck('archivo_path')->all(),
            ...$inspeccion->asignaciones->flatMap(function (VehiculoInspeccion5sAsignacion $asignacion): array {
                $evaluacion = $asignacion->evaluacion;

                return [
                    ...($evaluacion?->evidencias->pluck('archivo_path')->all() ?? []),
                    $evaluacion?->firma_conductor,
                    $evaluacion?->firma_flota,
                ];
            })->all(),
            $inspeccion->firma_conductor,
            $inspeccion->firma_flota,
        ])
            ->filter(fn (mixed $archivo) => is_string($archivo) && trim($archivo) !== '')
            ->unique()
            ->values()
            ->all();

        DB::transaction(function () use ($inspeccion): void {
            $evaluacionIds = $inspeccion->asignaciones()
                ->with('evaluacion')
                ->get()
                ->map(fn (VehiculoInspeccion5sAsignacion $asignacion) => $asignacion->evaluacion?->id)
                ->filter()
                ->values()
                ->all();

            VehiculoInspeccion5sRespuesta::query()
                ->where('inspeccion_id', $inspeccion->id)
                ->when(
                    $evaluacionIds !== [],
                    fn ($query) => $query->orWhereIn('evaluacion_id', $evaluacionIds)
                )
                ->delete();

            VehiculoInspeccion5sEvidencia::query()
                ->where('inspeccion_id', $inspeccion->id)
                ->when(
                    $evaluacionIds !== [],
                    fn ($query) => $query->orWhereIn('evaluacion_id', $evaluacionIds)
                )
                ->delete();

            $inspeccion->tripulantes()->delete();
            $inspeccion->asignaciones()->delete();
            $inspeccion->delete();
        });

        $archivosEliminados = $archivos === [] || Storage::disk('public')->delete($archivos);

        if (! $archivosEliminados) {
            Log::warning('No se pudieron eliminar todas las evidencias y firmas de una inspección 5S eliminada.', [
                'inspeccion_id' => $id,
                'cantidad_archivos' => count($archivos),
            ]);
        }

        return back()->with(
            'success',
            "Inspección 5S del vehículo {$inspeccion->placa} eliminada exitosamente."
        );
    }

    // ── Guardar inspección ────────────────────────────────────────────────────

    public function store(Request $request, InspeccionService5s $servicio): RedirectResponse
    {
        $esGestion = $this->esGestion($request);
        $esRescateGestion = $request->routeIs('flota.inspecciones-5s.rescates.store');
        $colaborador = $esGestion ? null : $this->colaboradorObligatorio($request);
        $rescateGestion = null;

        if (! $esGestion) {
            $this->autorizarDiligenciamiento($colaborador);
        }

        if ($esRescateGestion) {
            abort_unless($esGestion, 403);

            $contextoRescate = $request->validate([
                'conductor_rescate_id' => ['required', 'integer', 'exists:colaboradores,id'],
                'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
                'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->hoy()],
            ]);
            $rescateGestion = Colaborador::query()
                ->where('is_active', true)
                ->findOrFail($contextoRescate['conductor_rescate_id']);
            abort_unless(
                $this->esConductor($rescateGestion),
                403,
                'El colaborador seleccionado no tiene cargo de conductor.'
            );
        }

        $validated = $request->validate($this->reglas($request, esGestion: $esGestion), $this->mensajes());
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

        $item = ModulacionItem::with('modulacion')->findOrFail($validated['modulacion_item_id']);
        if ($esRescateGestion) {
            abort_unless(
                (int) $item->modulacion_id === (int) $validated['modulacion_id'],
                403,
                'La jornada no corresponde al vehículo seleccionado.'
            );
        }

        throw_if(
            ! filled(trim((string) ($item->doc_tras ?? ''))),
            ValidationException::withMessages([
                'modulacion_item_id' => 'La inspección 5S solo puede crearse para modulación con Documento de Transporte registrado.',
            ])
        );
        $datosFormulario = $servicio->datosFormulario(
            (int) $item->id,
            $validated['fecha'],
            $esGestion
                ? (int) ($rescateGestion?->id ?? $item->colaborador_id)
                : $colaborador->id
        );
        abort_unless((bool) $datosFormulario, 404, 'La jornada no coincide con la fecha indicada.');
        $inspeccionExistente = $datosFormulario['inspeccion'];
        if ($inspeccionExistente) {
            $inspeccionExistente->loadMissing('asignaciones.evaluacion.evidencias');
        }

        if ($esRescateGestion) {
            $asignacionExistente = $inspeccionExistente?->asignaciones
                ->filter(fn (VehiculoInspeccion5sAsignacion $asignacion) =>
                    (int) $asignacion->colaborador_id === (int) $rescateGestion->id
                    && $asignacion->reemplazado_en === null
                )
                ->last();
            abort_unless(
                $asignacionExistente?->evaluacion === null
                    || mb_strtolower(trim((string) ($asignacionExistente->evaluacion->estado ?? '')), 'UTF-8') !== 'realizada'
                    || $asignacionExistente->evaluacion->evidencias->isEmpty(),
                409,
                'El rescate ya tiene una evaluación; ábrala desde el historial para editarla.'
            );
        }

        $placa = $datosFormulario['placa'];
        $vehiculoId = $datosFormulario['vehiculo_id'];
        if (! $vehiculoId) {
            throw ValidationException::withMessages([
                'modulacion_item_id' => "La placa {$placa} de la modulación no está registrada en Flota. Registre el vehículo antes de guardar la inspección.",
            ]);
        }
        $centro = $datosFormulario['centro'];

        if (isset($validated['kilometraje_actual'])) {
            $this->validarKilometraje(
                $servicio,
                $vehiculoId,
                $validated['fecha'],
                (int) $validated['kilometraje_actual'],
                kilometrajeAnteriorCalculado: $datosFormulario['kilometraje_anterior'],
                anteriorYaConsultado: true
            );
        }

        $usuario = $request->user();
        $colaboradorId = $colaborador?->id ?? $rescateGestion?->id ?? $item->colaborador_id;
        $colaboradorOriginalId = (int) ($item->colaborador_id ?? $colaboradorId);
        $conductoresObligadosIds = $this->idsConductoresPlanificados($item);
        if ($conductoresObligadosIds !== []
            && ! in_array($colaboradorOriginalId, $conductoresObligadosIds, true)) {
            $colaboradorOriginalId = $conductoresObligadosIds[0];
        }
        if ($esGestion && ! $esRescateGestion && $conductoresObligadosIds === []) {
            throw ValidationException::withMessages([
                'modulacion_item_id' => 'La planeación no tiene conductores asignados para diligenciar la inspección 5S.',
            ]);
        }

        $colaboradorEvaluadoId = (int) ($colaboradorId ?? $colaboradorOriginalId);
        if ($esGestion && ! $esRescateGestion && ! in_array($colaboradorEvaluadoId, $conductoresObligadosIds, true)) {
            $colaboradorEvaluadoId = $conductoresObligadosIds[0];
        }

        $asignacionExistente = $inspeccionExistente?->asignaciones
            ->where('colaborador_id', $colaboradorEvaluadoId)
            ->whereNull('reemplazado_en')
            ->last();
        $evaluacionExistente = $asignacionExistente?->evaluacion;
        if ($evaluacionExistente) {
            $estadoExistente = mb_strtolower(trim((string) $evaluacionExistente->estado), 'UTF-8');
            abort_unless(
                $estadoExistente !== 'no_aplica'
                    && ! ($estadoExistente === 'realizada' && $evaluacionExistente->evidencias->isNotEmpty()),
                409,
                'Esta evaluación ya está completa; use la opción Editar desde el historial.'
            );
        }

        $evidencias = [];
        $firmaConductorPath = null;
        $firmaFlotaPath = null;
        try {
            $evidencias = $this->guardarEvidencias($request, $placa);
            $firmaConductorPath = $esGestion ? null : $this->guardarFirma($request->file('firma_conductor'), $placa, 'firma_conductor');
            $firmaFlotaPath = $esGestion ? $this->guardarFirma($request->file('firma_flota'), $placa, 'firma_flota') : null;

            $inspeccion = DB::transaction(function () use (
                $validated,
                $item,
                $datosFormulario,
                $placa,
                $centro,
                $vehiculoId,
                $colaboradorId,
                $colaboradorOriginalId,
                $colaboradorEvaluadoId,
                $conductoresObligadosIds,
                $evidencias,
                $firmaConductorPath,
                $firmaFlotaPath,
                $usuario,
                $esGestion,
                $esRescateGestion
            ): VehiculoInspeccion5s {
            $itemBloqueado = ModulacionItem::query()->lockForUpdate()->findOrFail($item->id);
            $inspeccionExistente = VehiculoInspeccion5s::query()
                ->where('modulacion_item_id', $itemBloqueado->id)
                ->lockForUpdate()
                ->first();

            if ($inspeccionExistente) {
                $inspeccion = $inspeccionExistente;
            } else {
                $inspeccion = VehiculoInspeccion5s::create(
                collect($validated)
                    ->only(['modulacion_item_id', 'fecha', 'observaciones_generales'])
                    ->merge([
                        // Se toma del item para que no pueda llegar una modulación ajena
                        'modulacion_id' => $item->modulacion_id,
                        'vehiculo_id' => $vehiculoId,
                        'centro' => $centro,
                        'fecha_hora' => now(),
                        'colaborador_id' => $colaboradorOriginalId,
                        'firma_conductor' => null,
                        'firmado_conductor_at' => null,
                        'usuario_flota_id' => null,
                        'firma_flota' => null,
                        'firmado_flota_at' => null,
                        'estado' => 'borrador',
                        'observaciones_generales' => null,
                    ])
                    ->all()
                );
            }

            foreach ($conductoresObligadosIds as $obligadoId) {
                $asignacionPlanificada = $inspeccion->asignaciones()
                    ->where('colaborador_id', $obligadoId)
                    ->where(function ($query): void {
                        $query->whereNull('reemplazado_en')
                            ->orWhereRaw("LOWER(TRIM(tipo)) = ?", ['rescate']);
                    })
                    ->latest('asignado_en')
                    ->first();

                if (! $asignacionPlanificada) {
                    $asignacionPlanificada = $inspeccion->asignaciones()->create([
                        'colaborador_id' => $obligadoId,
                        'tipo' => 'original',
                        'asignado_en' => $itemBloqueado->created_at ?? now(),
                    ]);
                }
                $asignacionPlanificada->evaluacion()->firstOrCreate([], [
                    'estado' => 'pendiente',
                ]);
            }

            if ($esRescateGestion) {
                $ahora = now();
                $asignacionesOriginalesActivas = $inspeccion->asignaciones()
                    ->where('tipo', 'original')
                    ->whereNull('reemplazado_en')
                    ->get();

                foreach ($asignacionesOriginalesActivas as $asignacionOriginal) {
                    $asignacionOriginal->update(['reemplazado_en' => $ahora]);
                    $asignacionOriginal->evaluacion?->update([
                        'estado' => 'no_aplica',
                        'fecha_realizacion' => null,
                        'realizado_por_colaborador_id' => null,
                    ]);
                }
            }

            $asignacionEfectiva = $inspeccion->asignaciones()
                ->where('colaborador_id', $colaboradorEvaluadoId)
                ->whereNull('reemplazado_en')
                ->with('evaluacion')
                ->latest('asignado_en')
                ->first();

            if (! $asignacionEfectiva) {
                $tipoAsignacion = ! $esRescateGestion
                    && in_array($colaboradorEvaluadoId, $conductoresObligadosIds, true)
                    ? 'original'
                    : 'rescate';
                $asignacionEfectiva = $inspeccion->asignaciones()->create([
                    'colaborador_id' => $colaboradorEvaluadoId,
                    'tipo' => $tipoAsignacion,
                    'asignado_en' => now(),
                    'asignado_por' => $esGestion ? $usuario->id : null,
                ]);
            }

            $evaluacion = $asignacionEfectiva->evaluacion;
            if (! $evaluacion) {
                $evaluacion = $asignacionEfectiva->evaluacion()->create([
                    'estado' => 'pendiente',
                ]);
            }

            $evaluacion->update([
                'estado' => ! empty($evidencias) ? 'realizada' : 'pendiente',
                'realizado_por_colaborador_id' => ! empty($evidencias)
                    ? $colaboradorEvaluadoId
                    : null,
                'fecha_realizacion' => ! empty($evidencias) ? now() : null,
                'observaciones' => $validated['observaciones_generales'] ?? $evaluacion->observaciones,
                'firma_conductor' => $firmaConductorPath ?? $evaluacion->firma_conductor,
                'firmado_conductor_at' => $firmaConductorPath ? now() : $evaluacion->firmado_conductor_at,
                'firma_flota' => $firmaFlotaPath ?? $evaluacion->firma_flota,
                'firmado_flota_at' => $firmaFlotaPath ? now() : $evaluacion->firmado_flota_at,
                'usuario_flota_id' => $esGestion ? $usuario->id : $evaluacion->usuario_flota_id,
                'kilometraje_actual' => $validated['kilometraje_actual'] ?? $evaluacion->kilometraje_actual,
            ]);

            foreach ($evidencias ?? [] as $evidencia) {
                $evaluacion->evidencias()->create([
                    'inspeccion_id' => $inspeccion->id,
                    'archivo_path' => $evidencia['path'],
                    'nombre_original' => $evidencia['nombre_original'],
                ]);
            }

            $this->sincronizarTripulantesIniciales(
                $inspeccion,
                $esRescateGestion
                    ? $colaboradorOriginalId
                    : ($esGestion
                        ? $colaboradorId
                        : ($item->colaborador_id ? (int) $item->colaborador_id : $colaboradorId)),
                $esGestion
                    ? null
                    : ($colaboradorId !== (int) $item->colaborador_id ? $colaboradorId : null)
            );
            $this->guardarCriterios($inspeccion, $validated['criterios'], $evaluacion);

            return $inspeccion;
            });
        } catch (\Throwable $exception) {
            $archivosNuevos = array_filter([
                ...array_column($evidencias ?? [], 'path'),
                $firmaConductorPath,
                $firmaFlotaPath,
            ]);
            if ($archivosNuevos !== []) {
                Storage::disk('public')->delete(array_values(array_unique($archivosNuevos)));
            }

            throw $exception;
        }

        if (! $esGestion) {
            $asignacionPropia = $inspeccion->asignaciones()
                ->where('colaborador_id', $colaborador->id)
                ->whereNull('reemplazado_en')
                ->latest('asignado_en')
                ->first();

            if ($asignacionPropia) {
                return redirect()
                    ->route('flota.inspecciones-5s.asignaciones.show', [
                        $inspeccion->id,
                        $asignacionPropia->id,
                    ])
                    ->with('success', "Inspección 5S del vehículo {$placa} registrada exitosamente.");
            }
        }

        if ($esRescateGestion) {
            $asignacionRescate = $inspeccion->asignaciones()
                ->where('colaborador_id', $colaboradorEvaluadoId)
                ->whereNull('reemplazado_en')
                ->latest('asignado_en')
                ->firstOrFail();

            return redirect()
                ->route('flota.inspecciones-5s.asignaciones.show', [
                    $inspeccion->id,
                    $asignacionRescate->id,
                ])
                ->with('success', "Inspección 5S del rescate {$placa} registrada exitosamente.");
        }

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "Inspección 5S del vehículo {$placa} registrada exitosamente.");
    }

    // ── Detalle de una inspección ─────────────────────────────────────────────

    public function show(
        Request $request,
        InspeccionService5s $servicio,
        int $id,
        ?int $asignacionId = null
    ): Response
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'modulacionItem.modulacion',
            'colaborador.user',
            'vehiculo',
            'respuestas.criterio',
            'evidenciasRelativas',
            'tripulantes.colaborador',
            'usuarioFlota',
        ])
            ->findOrFail($id);
        if (! $this->esGestion($request) && $asignacionId === null) {
            $asignacionId = $this->asignacionPropiaId($request, $inspeccion);
        }
        $asignacion = $this->asignacionEvaluacion($inspeccion, $asignacionId);

        abort_unless(
            $this->esGestion($request)
                || ($asignacion
                    ? $this->participaEnAsignacion($request, $asignacion)
                    : $this->participaEnInspeccion($request, $servicio, $inspeccion)),
            403,
            'No tienes acceso a esta inspección.'
        );

        return Inertia::render(
            'flota/inspecciones-5s/create',
            [
                ...$this->datosFormularioInspeccion($request, $servicio, $inspeccion, true, $asignacion),
                'puede_ver_historial' => $this->esGestion($request),
            ]
        );
    }

    public function exportarExcel(Request $request, InspeccionService5s $servicio, int $id): BinaryFileResponse
    {
        $inspeccion = VehiculoInspeccion5s::with([
            'modulacionItem.modulacion',
            'colaborador.user',
            'vehiculo',
            'respuestas.criterio',
            'evidenciasRelativas',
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

    public function historial(Request $request, InspeccionService5s $servicio): Response
    {
        $esGestion = $this->esGestion($request);
        $colaboradorRescate = $this->colaboradorDelUsuario($request);
        $idsPendientesRescate = [];

        if (! $esGestion) {
            abort_unless(
                $colaboradorRescate !== null,
                403,
                'Solo el personal de Flota, Administradores o conductores de rescate pueden acceder al historial.'
            );

            $idsPendientesRescate = $servicio->idsItemsPendientesDelRescate(
                $colaboradorRescate,
                null,
                in_array($request->input('centro', ''), self::CENTROS, true)
                    ? $request->input('centro')
                    : null
            );
            abort_unless(
                $idsPendientesRescate !== [],
                403,
                'No tienes pendientes habilitados como conductor de rescate.'
            );
        }

        abort_unless(
            $esGestion || $idsPendientesRescate !== [],
            403,
            'Solo el personal de Flota o Administradores pueden acceder al historial.'
        );

        $hoy = $this->hoy();
        $placa      = trim((string) $request->input('placa', ''));
        $centro     = $request->input('centro', '');
        $validated = $request->validate([
            'colaborador' => ['nullable', 'string', 'max:100'],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$hoy],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$hoy, 'after_or_equal:fecha_desde'],
            'estado' => ['nullable', 'in:todos,realizadas,pendientes'],
        ]);
        $fechaDesde = min(
            max($validated['fecha_desde'] ?? $hoy, self::FECHA_MINIMA_HISTORIAL),
            $hoy
        );
        $fechaHasta = min(
            max($validated['fecha_hasta'] ?? $hoy, self::FECHA_MINIMA_HISTORIAL),
            $hoy
        );
        $colaborador = trim((string) ($validated['colaborador'] ?? ''));
        $estado = $validated['estado'] ?? 'todos';

        $inspeccionesQuery = VehiculoInspeccion5s::query()
            ->where('fecha', '>=', $fechaDesde)
            ->where('fecha', '<=', $fechaHasta)
            ->when(
                ! $esGestion,
                fn ($q) => $q->whereIn('modulacion_item_id', $idsPendientesRescate)
            )
            ->when($placa !== '', fn ($q) => $q->whereHas(
                'vehiculo',
                fn ($vehiculoQuery) => $vehiculoQuery->withTrashed()->where('placa', 'like', "%{$placa}%")
            ))
            ->when(in_array($centro, self::CENTROS, true), fn ($q) => $q->where('centro', $centro))
            ->when($colaborador !== '', fn ($q) => $q->where(
                fn ($subquery) => $subquery
                    ->whereHas('colaborador', fn ($colaboradorQuery) => $colaboradorQuery
                        ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$colaborador}%"])
                        ->orWhere('cedula', 'like', "%{$colaborador}%"))
                    ->orWhereHas('tripulantes.colaborador', fn ($tripulanteQuery) => $tripulanteQuery
                        ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$colaborador}%"])
                        ->orWhere('cedula', 'like', "%{$colaborador}%"))
                    ->orWhereHas('asignaciones.colaborador', fn ($asignacionQuery) => $asignacionQuery
                       ->whereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$colaborador}%"])
                       ->orWhere('cedula', 'like', "%{$colaborador}%"))
            ));

        $inspeccionesRealizadas = (clone $inspeccionesQuery)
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
        $idsConductoresPorItem = $this->idsConductoresPlanificadosPorItems(
            $inspeccionesRealizadas->pluck('modulacionItem')->filter()->unique('id')->values()
        );
        $idsConductoresRealizados = collect($idsConductoresPorItem)->flatten()->unique()->values();
        $colaboradoresPlanificados = $idsConductoresRealizados->isEmpty()
            ? collect()
            : Colaborador::query()->whereIn('id', $idsConductoresRealizados)->get()->keyBy('id');
        $realizadas = $inspeccionesRealizadas
            ->map(function (VehiculoInspeccion5s $i) use (
                $idsConductoresPorItem,
                $colaboradoresPlanificados,
                $esGestion,
                $colaboradorRescate,
                $hoy
            ): array {
                $asignaciones = $i->asignaciones;
                $asignacionActual = $asignaciones
                    ->filter(fn ($asignacion) => $asignacion->reemplazado_en === null
                        && $asignacion->evaluacion?->estado !== 'no_aplica')
                    ->last();
                $conductores = $asignaciones
                    ->filter(fn ($asignacion) => $asignacion->evaluacion !== null
                        || $asignacion->reemplazado_en === null)
                    ->map(function (VehiculoInspeccion5sAsignacion $asignacion) use ($asignacionActual): array {
                        $evaluacion = $asignacion->evaluacion;
                        $respuestas = $evaluacion?->respuestas ?? collect();
                        $puntaje = $respuestas->filter(fn ($respuesta) => (bool) $respuesta->resultado)->count();
                        $tieneEvidencia = $evaluacion?->evidencias->isNotEmpty() ?? false;
                        $realizadorId = $evaluacion?->realizado_por_colaborador_id;
                        $estaEvaluacionCorrespondeAlRealizador = $realizadorId === null
                            || (int) $realizadorId === (int) $asignacion->colaborador_id;
                        $reemplazadoPor = $asignacion->reemplazado_en !== null
                            && $asignacion->evaluacion?->estado === 'no_aplica'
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
                            'puntaje' => $respuestas->isNotEmpty() && $estaEvaluacionCorrespondeAlRealizador ? $puntaje : null,
                            'porcentaje' => $respuestas->isNotEmpty() && $estaEvaluacionCorrespondeAlRealizador
                                ? (int) round(($puntaje / 11) * 100)
                                : null,
                            'responsable_actual' => $asignacion->id === $asignacionActual?->id,
                        ];
                    })
                    ->values();
                $evaluacionActual = $asignacionActual?->evaluacion;
                $realizada = $evaluacionActual?->estado === 'realizada'
                    && $evaluacionActual->evidencias->isNotEmpty();
                if ($asignaciones->isEmpty()) {
                    $realizada = $i->evidenciasRelativas->isNotEmpty();
                }
                $evaluacionRealizada = $asignaciones->first(
                    fn ($asignacion) => $asignacion->evaluacion?->estado === 'realizada'
                        && $asignacion->evaluacion->evidencias->isNotEmpty()
                );
                $evaluacionRealizadaConRealizador = $evaluacionRealizada?->evaluacion;
                $respuestasActuales = $evaluacionRealizadaConRealizador?->respuestas
                    ?? $evaluacionActual?->respuestas
                    ?? $i->respuestas;
                $puntaje = $respuestasActuales->filter(fn ($respuesta) => (bool) $respuesta->resultado)->count();
                $idsPlanificados = $idsConductoresPorItem[$i->modulacion_item_id] ?? [];
                $colaboradorLegadoId = (int) ($i->colaborador_id ?? 0);
                if ($conductores->isEmpty()
                    && ($idsPlanificados === [] || in_array($colaboradorLegadoId, $idsPlanificados, true))) {
                    $conductores = collect([[
                        'nombre' => $i->colaborador_nombres,
                        'colaborador_id' => $i->colaborador_id,
                        'cedula' => null,
                        'asignacion_id' => null,
                        'tiene_evaluacion' => false,
                        'diligenciada_por' => $realizada
                            ? ($i->usuarioFlota?->name ?? $i->colaborador_nombres)
                            : null,
                        'tipo' => 'original',
                        'estado' => $realizada ? 'realizada' : 'pendiente',
                        'tiene_evidencia' => $i->evidenciasRelativas->isNotEmpty(),
                        'reemplazado_por' => null,
                        'puntaje' => $respuestasActuales->isNotEmpty() ? $puntaje : null,
                        'porcentaje' => $respuestasActuales->isNotEmpty() ? (int) round(($puntaje / 11) * 100) : null,
                        'responsable_actual' => true,
                    ]]);
                }
                $idsAsignados = $asignaciones->pluck('colaborador_id')->map(fn ($id) => (int) $id)->all();
                if ($asignaciones->isEmpty()
                    && in_array($colaboradorLegadoId, $idsPlanificados, true)) {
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
                    'id' => $i->id,
                    'modulacion_item_id' => $i->modulacion_item_id,
                    'placa' => $i->placa,
                    'fecha' => $i->fecha->format('Y-m-d'),
                    'centro' => $i->centro,
                    'colaborador_nombres' => $i->colaborador_nombres,
                    'diligenciada_por' => $evaluacionActual?->usuarioFlota?->name
                        ?? $asignacionActual?->colaborador?->nombre_completo
                        ?? $i->usuarioFlota?->name
                        ?? $i->colaborador_nombres,
                    'conductor_realizo' => $evaluacionRealizada?->colaborador?->nombre_completo
                        ?? ($realizada
                            ? ($asignacionActual?->colaborador?->nombre_completo ?? $i->colaborador_nombres)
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
                            && (int) $colaboradorRescate->id === (int) ($i->colaborador_id ?? 0)
                            && $i->fecha->format('Y-m-d') === $hoy
                        ),
                ];
            });
        $pendientesQuery = ModulacionItem::query()
            ->with('modulacion')
            ->whereNotNull('doc_tras')
            ->whereRaw("TRIM(doc_tras) <> ''")
            ->when(
                ! $esGestion,
                fn ($query) => $query->whereNotExists(fn ($e) => $e
                    ->selectRaw('1')
                    ->from('vehiculo_inspecciones_5s as inspecciones_rescate')
                    ->whereColumn('inspecciones_rescate.modulacion_item_id', 'modulacion_items.id'))
            )
            ->when(
                ! $esGestion,
                fn ($query) => $query->whereIn('id', $idsPendientesRescate)
            )
            ->whereHas('modulacion', fn ($query) => $query
                ->where('fecha', '>=', $fechaDesde)
                ->where('fecha', '<=', $fechaHasta)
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
                    ->orWhereExists(function ($tripulanteQuery) use ($colaborador): void {
                        $tripulanteQuery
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
                            ->where(function ($nombreQuery) use ($colaborador): void {
                                $nombreQuery
                                    ->whereRaw(
                                        "CONCAT(tripulante_colaborador.nombres, ' ', tripulante_colaborador.apellidos) LIKE ?",
                                        ["%{$colaborador}%"]
                                    )
                                    ->orWhere('tripulante_colaborador.cedula', 'like', "%{$colaborador}%");
                            });
                    })
            ))
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('vehiculo_inspecciones_5s as inspecciones')
                ->whereColumn('inspecciones.modulacion_item_id', 'modulacion_items.id'));

        $pendientesItems = $pendientesQuery
            ->get()
            ->sortByDesc(fn (ModulacionItem $item) => $item->modulacion?->fecha)
            ->sortBy('placa')
            ->values();
        $idsConductoresPorItem = $this->idsConductoresPlanificadosPorItems($pendientesItems);
        $idsConductoresPendientes = collect($idsConductoresPorItem)->flatten()->unique()->values();
        $colaboradoresPendientes = $idsConductoresPendientes->isEmpty()
            ? collect()
            : Colaborador::query()->whereIn('id', $idsConductoresPendientes)->get()->keyBy('id');
        $pendientes = $pendientesItems
            ->map(function (ModulacionItem $item) use ($fechaDesde, $idsConductoresPorItem, $colaboradoresPendientes): array {
                $fechaModulacion = $item->modulacion?->fecha;
                $fechaFila = is_string($fechaModulacion)
                    ? substr($fechaModulacion, 0, 10)
                    : ($fechaModulacion?->format('Y-m-d') ?? $fechaDesde);
                $conductores = collect($idsConductoresPorItem[$item->id] ?? [])
                    ->map(fn (int $id) => $colaboradoresPendientes->get($id))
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
                $nombreConductor = $conductores->first()['nombre'] ?? trim((string) ($item->nombres ?? ''));

                return [
                    'id'                  => null,
                    'modulacion_item_id'  => $item->id,
                    'placa'               => strtoupper(trim($item->placa)),
                    'fecha'               => $fechaFila,
                    'centro'              => $item->modulacion?->centro ?? '',
                    'colaborador_nombres' => $nombreConductor,
                    'diligenciada_por'    => null,
                    'conductor_realizo'   => null,
                    'conductor_pendiente' => $conductores->pluck('nombre')->all(),
                    'conductores'         => $conductores->all(),
                    'puntaje'             => null,
                    'porcentaje'          => null,
                    'estado'              => 'pendiente',
                ];
            });

        $filasTodas = $realizadas->concat($pendientes);
        $inspeccionesRealizadas = $realizadas->sum(
            fn (array $fila) => collect($fila['conductores'])->where('estado', 'realizada')->count()
        );
        $inspeccionesFaltantes = $realizadas->sum(
            fn (array $fila) => collect($fila['conductores'])->where('estado', 'pendiente')->count()
        ) + $pendientes->sum(fn (array $fila) => count($fila['conductores']));
        $filas = $filasTodas->flatMap(function (array $fila) use ($estado, $colaborador) {
            $conductores = collect($fila['conductores'] ?? []);
            if ($colaborador !== '') {
                $busqueda = mb_strtolower($colaborador, 'UTF-8');
                $conductores = $conductores->filter(function (array $conductor) use ($busqueda): bool {
                    $nombre = mb_strtolower((string) ($conductor['nombre'] ?? ''), 'UTF-8');
                    $cedula = mb_strtolower((string) ($conductor['cedula'] ?? ''), 'UTF-8');

                    return str_contains($nombre, $busqueda) || str_contains($cedula, $busqueda);
                });
            }
            if ($conductores->isEmpty()) {
                $estadoConductor = $estado === 'realizadas' ? 'realizada' : 'pendiente';
                return $estado === 'todos' || $fila['estado'] === $estadoConductor ? [$fila] : [];
            }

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
                ->values();
        });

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

                $ordenEstado = ['realizada' => 0, 'no_aplica' => 1, 'pendiente' => 2];

                return ($ordenEstado[$a['estado']] ?? 3) <=> ($ordenEstado[$b['estado']] ?? 3);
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
        $rescatesPendientes = $esGestion
            ? $servicio->conductoresRescateParaHistorial(
                $fechaDesde,
                min($fechaHasta, $hoy),
                in_array($centro, self::CENTROS, true) ? $centro : null
            )->all()
            : [];

        return Inertia::render('flota/inspecciones-5s/historial', [
            'inspecciones' => $inspecciones,
            'resumen' => [
                'realizadas' => $inspeccionesRealizadas,
                'faltantes' => $inspeccionesFaltantes,
            ],
            'filters'      => compact('fechaDesde', 'fechaHasta', 'placa', 'centro', 'colaborador', 'estado'),
            'hoy'          => $hoy,
            'fechaMinima'  => self::FECHA_MINIMA_HISTORIAL,
            'puedeGestionar' => $esGestion,
            'colaborador_id_actual' => $esGestion ? null : $colaboradorRescate?->id,
            'rescates_pendientes' => $rescatesPendientes,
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
        return $this->cargoEsConductor($colaborador->cargo);
    }

    private function cargoEsConductor(?string $cargo): bool
    {
        return str_contains(mb_strtoupper(trim((string) $cargo), 'UTF-8'), 'CONDUCTOR');
    }

    private function autorizarEdicion(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion,
        ?VehiculoInspeccion5sAsignacion $asignacion = null
    ): void {
        abort_unless(
            $this->usuarioPuedeEditar($request, $servicio, $inspeccion, $asignacion),
            403,
            'Solo el conductor asignado puede editar esta inspección el mismo día; Flota/Administrador puede editarla cualquier día.'
        );
    }

    private function usuarioPuedeEditar(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion,
        ?VehiculoInspeccion5sAsignacion $asignacion = null
    ): bool {
        if ($this->esGestion($request)) {
            return true;
        }

        $colaborador = $this->colaboradorDelUsuario($request);

        if ($asignacion !== null) {
            return $colaborador !== null
                && $this->esConductor($colaborador)
                && (int) $asignacion->colaborador_id === (int) $colaborador->id
                && $asignacion->evaluacion !== null
                && $inspeccion->fecha->format('Y-m-d') === $this->hoy();
        }

        // Compatibilidad con inspecciones creadas antes de la separación por asignaciones.
        // Una inspección sin asignaciones sigue siendo editable por su conductor asociado.
        return $colaborador !== null
            && $this->esConductor($colaborador)
            && $inspeccion->fecha->format('Y-m-d') === $this->hoy()
            && $this->participaEnInspeccion($request, $servicio, $inspeccion);
    }

    private function participaEnAsignacion(
        Request $request,
        VehiculoInspeccion5sAsignacion $asignacion
    ): bool {
        $colaborador = $this->colaboradorDelUsuario($request);

        return $colaborador !== null
            && $this->esConductor($colaborador)
            && (int) $asignacion->colaborador_id === (int) $colaborador->id
            && $asignacion->evaluacion !== null;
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
        $tieneAsignaciones = $inspeccion->asignaciones()->exists();
        if ($tieneAsignaciones) {
            return $colaborador !== null && $inspeccion->asignaciones()
                ->where('colaborador_id', $colaborador->id)
                ->whereNull('reemplazado_en')
                ->whereHas('evaluacion', fn ($query) => $query->where('estado', '!=', 'no_aplica'))
                ->exists();
        }

        return $colaborador
            && (
                $inspeccion->tripulantes()
                    ->where('colaborador_id', $colaborador->id)
                    ->exists()
                || (
                    $item
                    && $servicio->colaboradorEstaEnItem(
                        $item,
                        $colaborador->id,
                        trim((string) $colaborador->cedula)
                    )
                )
            );
    }

    private function autorizarAsignacion(
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        int $itemId,
        string $fecha
    ): void {
        $inspeccion = VehiculoInspeccion5s::query()
            ->where('modulacion_item_id', $itemId)
            ->first();

        if ($inspeccion) {
            abort_unless(
                $inspeccion->asignaciones()
                    ->where('colaborador_id', $colaborador->id)
                    ->whereNull('reemplazado_en')
                    ->whereHas('evaluacion', fn ($query) => $query->where('estado', '!=', 'no_aplica'))
                    ->exists()
                    || (int) $inspeccion->colaborador_id === (int) $colaborador->id
                    || $servicio->puedeAccederComoRescate($colaborador, $itemId, $fecha),
                403,
                'Solo puedes diligenciar tu asignación individual o un rescate autorizado.'
            );

            return;
        }

        $item = ModulacionItem::query()->find($itemId);
        $puedeCrear = $item !== null && (
            ($item->colaborador_id !== null && (int) $item->colaborador_id === (int) $colaborador->id)
            || $servicio->validarAcceso($colaborador, $itemId, $fecha)
            || $servicio->puedeAccederComoRescate($colaborador, $itemId, $fecha)
        );

        abort_unless(
            $puedeCrear,
            403,
            'Solo el conductor original o el rescate registrado puede diligenciar la inspección 5S.'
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
                'puede_diligenciar' => $this->esConductor($colaborador)
                    && $v['fecha'] === $hoy
                    && ! $v['inspeccion_completada'],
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

        $datos = $servicio->datosFormulario($itemId, $fecha, $colaborador->id);
        abort_unless((bool) $datos, 404, 'No se encontró el item de planeación.');

        // Si la inspección ya existe, se redirige al detalle
        return match ((bool) $datos['inspeccion']) {
            true  => redirect()->route('flota.inspecciones-5s.edit', $datos['inspeccion']->id),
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
                'kilometraje_anterior' => $datos['kilometraje_anterior'] ?? null,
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
            'kilometraje_anterior' => $datos['kilometraje_anterior'] ?? null,
            'kilometraje_requerido' => true,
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

    private function kilometrajeAnterior(
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): ?int
    {
        return $servicio->kilometrajeAnteriorPorVehiculo(
            (int) $inspeccion->vehiculo_id,
            $inspeccion->fecha->toDateString(),
            (int) $inspeccion->id
        );
    }

    private function validarKilometraje(
        InspeccionService5s $servicio,
        int $vehiculoId,
        string $fecha,
        int $kilometraje,
        ?int $inspeccionId = null,
        ?int $kilometrajeAnteriorCalculado = null,
        bool $anteriorYaConsultado = false
    ): void {
        $anterior = $anteriorYaConsultado
            ? $kilometrajeAnteriorCalculado
            : $servicio->kilometrajeAnteriorPorVehiculo($vehiculoId, $fecha, $inspeccionId);

        if ($anterior !== null && $kilometraje < $anterior) {
            throw ValidationException::withMessages([
                'kilometraje_actual' => "El kilometraje no puede ser menor al último valor registrado para este vehículo ({$anterior} km).",
            ]);
        }

        $siguiente = $servicio->kilometrajeSiguientePorVehiculo($vehiculoId, $fecha, $inspeccionId);

        if ($siguiente !== null && $kilometraje > $siguiente) {
            throw ValidationException::withMessages([
                'kilometraje_actual' => "El kilometraje no puede superar el siguiente valor registrado para este vehículo ({$siguiente} km).",
            ]);
        }
    }

    private function guardarEvidencias(Request $request, string $placa): array
    {
        $evidencias = [];

        try {
            foreach ($request->file('evidencias', []) as $archivo) {
                $ruta = $archivo->store("flota/inspecciones-5s/{$placa}", 'public');
                if (! is_string($ruta) || $ruta === '') {
                    throw ValidationException::withMessages([
                        'evidencias' => 'No se pudo guardar una de las fotografías. Intenta nuevamente.',
                    ]);
                }

                $evidencias[] = [
                    'path' => $ruta,
                    'nombre_original' => basename(str_replace('\\', '/', $archivo->getClientOriginalName())),
                ];
            }
        } catch (\Throwable $exception) {
            $rutas = array_column($evidencias, 'path');
            if ($rutas !== [] && ! Storage::disk('public')->delete($rutas)) {
                Log::warning('No se pudieron limpiar fotografías después de fallar su almacenamiento.', [
                    'cantidad_archivos' => count($rutas),
                ]);
            }

            throw $exception;
        }

        return $evidencias;
    }

    private function guardarFirma(UploadedFile $firma, string $placa, string $campo): string
    {
        $ruta = $firma->store("flota/inspecciones-5s/{$placa}/firmas", 'public');
        if (! is_string($ruta) || $ruta === '') {
            throw ValidationException::withMessages([
                $campo => 'No se pudo guardar la firma. Intenta nuevamente.',
            ]);
        }

        return $ruta;
    }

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

    private function sincronizarTripulantesIniciales(
        VehiculoInspeccion5s $inspeccion,
        ?int $conductorPrincipalId,
        ?int $tripulanteAdicionalId
    ): void {
        foreach (array_filter([$conductorPrincipalId, $tripulanteAdicionalId]) as $colaboradorId) {
            if (Colaborador::query()->whereKey($colaboradorId)->exists()) {
                $inspeccion->tripulantes()->firstOrCreate([
                    'colaborador_id' => $colaboradorId,
                ]);
            }
        }
    }

    private function evaluacionActual(VehiculoInspeccion5s $inspeccion): ?VehiculoInspeccion5sEvaluacion
    {
        return $inspeccion->asignaciones()
            ->whereNull('reemplazado_en')
            ->whereHas('evaluacion', fn ($query) => $query->where('estado', '!=', 'no_aplica'))
            ->with('evaluacion')
            ->latest('asignado_en')
            ->first()
            ?->evaluacion;
    }

    private function asignacionEvaluacion(
        VehiculoInspeccion5s $inspeccion,
        ?int $asignacionId
    ): ?VehiculoInspeccion5sAsignacion {
        if ($asignacionId === null) {
            return null;
        }

        $asignacion = $inspeccion->asignaciones()
            ->with('evaluacion')
            ->findOrFail($asignacionId);

        abort_unless($asignacion->evaluacion !== null, 404);

        return $asignacion;
    }

    private function asignacionPropiaId(
        Request $request,
        VehiculoInspeccion5s $inspeccion
    ): ?int {
        $colaborador = $this->colaboradorDelUsuario($request);
        if ($colaborador === null) {
            return null;
        }

        return $inspeccion->asignaciones()
            ->where('colaborador_id', $colaborador->id)
            ->whereNull('reemplazado_en')
            ->whereHas('evaluacion', fn ($query) => $query->where('estado', '!=', 'no_aplica'))
            ->with('evaluacion')
            ->latest('asignado_en')
            ->value('id');
    }

    // ── Helpers privados: validación ──────────────────────────────────────────

    private function ordenCriterio(string $criterio): int
    {
        $ordenes = [
            's1_c1' => 1, 's1_c2' => 2,
            's2_c1' => 3, 's2_c2' => 4,
            's3_c1' => 5, 's3_c2' => 6, 's3_c3' => 7,
            's4_c1' => 8, 's4_c2' => 9,
            's5_c1' => 10, 's5_c2' => 11,
        ];

        return $ordenes[$criterio];
    }

    private function claveCriterioPorOrden(int $orden): string
    {
        $claves = [
            1 => 's1_c1', 2 => 's1_c2',
            3 => 's2_c1', 4 => 's2_c2',
            5 => 's3_c1', 6 => 's3_c2', 7 => 's3_c3',
            8 => 's4_c1', 9 => 's4_c2',
            10 => 's5_c1', 11 => 's5_c2',
        ];

        return $claves[$orden] ?? '';
    }

    private function guardarCriterios(
        VehiculoInspeccion5s $inspeccion,
        array $criterios,
        VehiculoInspeccion5sEvaluacion $evaluacion
    ): void
    {
        $catalogo = VehiculoInspeccion5sCriterio::query()
            ->whereIn('orden', array_map(
                fn (string $criterio) => $this->ordenCriterio($criterio),
                VehiculoInspeccion5s::criterioKeys()
            ))
            ->get()
            ->keyBy('orden');
        $respuestasExistentes = $evaluacion->respuestas()
            ->get()
            ->keyBy('criterio_id');
        $ahora = now();
        $filas = [];

        foreach (VehiculoInspeccion5s::criterioKeys() as $criterio) {
            $resultado = (bool) $criterios[$criterio]['resultado'];
            $accionCorrectiva = trim((string) ($criterios[$criterio]['accion_correctiva'] ?? ''));
            $orden = $this->ordenCriterio($criterio);
            $criterioCatalogo = $catalogo->get($orden);
            if (! $criterioCatalogo) {
                continue;
            }

            if (! $resultado && $accionCorrectiva === '') {
                $accionCorrectiva = (string) ($respuestasExistentes->get($criterioCatalogo->id)?->accion_correctiva ?? '');
            }

            $filas[] = [
                'inspeccion_id' => $inspeccion->id,
                'evaluacion_id' => $evaluacion->id,
                'criterio_id' => $criterioCatalogo->id,
                'resultado' => $resultado,
                'hallazgo' => $resultado ? null : $accionCorrectiva,
                'accion_correctiva' => $resultado ? null : $accionCorrectiva,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
        }

        if ($filas !== []) {
            DB::table('vehiculo_inspeccion_5s_respuestas')->upsert(
                $filas,
                ['evaluacion_id', 'criterio_id'],
                ['inspeccion_id', 'resultado', 'hallazgo', 'accion_correctiva', 'updated_at']
            );
        }
    }

    private function actualizarCriterios(
        VehiculoInspeccion5s $inspeccion,
        array $criterios,
        ?VehiculoInspeccion5sEvaluacion $evaluacion
    ): void
    {
        $relacionRespuestas = $evaluacion?->respuestas() ?? $inspeccion->respuestas();
        $catalogo = VehiculoInspeccion5sCriterio::query()
            ->whereIn('orden', array_map(
                fn (string $criterio) => $this->ordenCriterio($criterio),
                array_keys($criterios)
            ))
            ->get()
            ->keyBy('orden');
        $respuestasExistentes = $relacionRespuestas->get()->keyBy('criterio_id');

        foreach ($criterios as $criterio => $datos) {
            $criterioId = $catalogo->get($this->ordenCriterio($criterio))?->id;
            $criterioExistente = $criterioId
                ? $respuestasExistentes->get($criterioId)
                : null;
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
                'inspeccion_id' => $inspeccion->id,
                'resultado' => $resultado,
                'hallazgo' => $resultado ? null : $accionCorrectiva,
                'accion_correctiva' => $accionCorrectiva,
            ]);
        }
    }

    private function reglas(
        Request $request,
        bool $edicion = false,
        array $evidenciasExistentes = [],
        bool $esGestion = false,
        ?VehiculoInspeccion5s $inspeccion = null,
        ?VehiculoInspeccion5sAsignacion $asignacion = null
    ): array
    {
        $criterios = VehiculoInspeccion5s::criterioKeys();
        $evaluacionEdicion = $edicion && $inspeccion
            ? ($asignacion?->evaluacion ?? $this->evaluacionActual($inspeccion))
            : null;
        $catalogoCriterios = VehiculoInspeccion5sCriterio::query()
            ->whereIn('orden', array_map(
                fn (string $criterio) => $this->ordenCriterio($criterio),
                $criterios
            ))
            ->get()
            ->keyBy('orden');
        $respuestasEdicion = $evaluacionEdicion?->respuestas()->get()
            ?? ($inspeccion ? $inspeccion->respuestas()->get() : collect());
        $respuestasEdicion = $respuestasEdicion->keyBy('criterio_id');
        $esRescate = mb_strtolower(trim((string) ($asignacion?->tipo ?? '')), 'UTF-8') === 'rescate';
        $reglasKilometraje = $esRescate
            ? ($edicion
                ? ['sometimes', 'nullable', 'integer', 'min:0']
                : ['prohibited'])
            : ($edicion
                ? ['sometimes', 'required', 'integer', 'min:0']
                : ['required', 'integer', 'min:0']);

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
            'kilometraje_segunda_jornada' => $edicion
                ? ['sometimes', 'nullable', 'integer', 'min:0']
                : ['prohibited'],
            'observaciones_generales' => ['nullable', 'string', 'max:2000'],
            'evidencias' => ['nullable', 'array', 'max:'.max(0, 5 - $evidenciasRestantes)],
            'evidencias.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'evidencias_eliminar' => ['nullable', 'array'],
            'evidencias_eliminar.*' => ['required', 'string', 'distinct', Rule::in($evidenciasExistentes)],
        ];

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
                $evaluacionEdicion?->firma_flota ?? $inspeccion?->firma_flota,
                $evaluacionEdicion?->usuario_flota_id ?? $inspeccion?->usuario_flota_id,
                (int) $request->user()->id,
            )
                ? ['nullable', 'image', 'mimes:png', 'max:2048']
                : ['prohibited'];
        } else {
            $reglas['firma_conductor'] = $this->puedeEditarFirmaConductor($request, $inspeccion, $evaluacionEdicion)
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

            $criterioId = $catalogoCriterios->get($this->ordenCriterio($criterio))?->id;
            $respuestaExistenteEnBd = $criterioId
                ? $respuestasEdicion->get($criterioId)
                : null;
            $accionExistenteEnBd = $edicion && $respuestaExistenteEnBd
                ? (string) ($respuestaExistenteEnBd->accion_correctiva ?? '')
                : '';
            $resultadoExistenteEnBd = $edicion && $respuestaExistenteEnBd
                ? (bool) $respuestaExistenteEnBd->resultado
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
            'kilometraje_segunda_jornada.integer' => 'El kilometraje de la segunda jornada debe ser un número entero.',
            'kilometraje_segunda_jornada.min' => 'El kilometraje de la segunda jornada no puede ser negativo.',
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
            $inspeccion->usuarioFlota?->name
                ?? $inspeccion->colaborador?->user?->name
                ?? $inspeccion->colaborador_nombres
                ?? ''
        );
    }

    /**
     * @return array<int, int>
     */
    private function idsConductoresPlanificados(ModulacionItem $item): array
    {
        return $this->idsConductoresPlanificadosPorItems(collect([$item]))[(int) $item->id] ?? [];
    }

    /**
     * @param Collection<int, ModulacionItem> $items
     * @return array<int, array<int, int>>
     */
    private function idsConductoresPlanificadosPorItems(Collection $items): array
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

    private function tripulantesInspeccion(
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion
    ): array {
        $tripulantes = $inspeccion->modulacionItem
            ? $servicio->tripulantesDelItem($inspeccion->modulacionItem)
            : [];

        foreach ($inspeccion->tripulantes()->with('colaborador')->get() as $tripulante) {
            $colaborador = $tripulante->colaborador;
            if (! $colaborador || (int) $colaborador->id === (int) $inspeccion->colaborador_id) {
                continue;
            }

            $tripulantes[] = [
                'nombres' => trim("{$colaborador->nombres} {$colaborador->apellidos}"),
                'cedula' => (string) $colaborador->cedula,
                'cargo' => (string) ($colaborador->cargo ?? 'Conductor'),
            ];
        }

        return $tripulantes;
    }

    private function datosFormularioInspeccion(
        Request $request,
        InspeccionService5s $servicio,
        VehiculoInspeccion5s $inspeccion,
        bool $soloLectura = false,
        ?VehiculoInspeccion5sAsignacion $asignacion = null
    ): array {
        $usuarioId = (int) $request->user()->id;
        $esGestion = $this->esGestion($request);
        $evaluacion = $asignacion?->evaluacion ?? $this->evaluacionActual($inspeccion);
        $inspeccion->loadMissing([
            'respuestas.criterio',
            'evidenciasRelativas',
            'usuarioFlota',
            'vehiculo',
            'colaborador.user',
        ]);
        if ($evaluacion) {
            $evaluacion->loadMissing([
                'respuestas.criterio',
                'evidencias',
                'asignacion.colaborador.user',
                'usuarioFlota',
            ]);
        }
        $respuestas = $evaluacion?->respuestas ?? $inspeccion->respuestas;
        $evidencias = $evaluacion?->evidencias ?? $inspeccion->evidenciasRelativas;
        $firmaConductor = $evaluacion?->firma_conductor ?? $inspeccion->firma_conductor;
        $firmaFlota = $evaluacion?->firma_flota ?? $inspeccion->firma_flota;
        $usuarioFlotaId = $evaluacion?->usuario_flota_id ?? $inspeccion->usuario_flota_id;
        $puedeFirmarFlota = ! $soloLectura
            && $esGestion
            && $this->puedeEditarFirma(
                $firmaFlota,
                $usuarioFlotaId,
                $usuarioId,
            );
        $puedeFirmarConductor = ! $soloLectura
            && ! $esGestion
            && $this->puedeEditarFirmaConductor($request, $inspeccion, $evaluacion);

        return [
            'inspeccion_id' => $inspeccion->id,
            'asignacion_id' => $asignacion?->id,
            'es_rescate' => mb_strtolower(trim((string) ($asignacion?->tipo ?? '')), 'UTF-8') === 'rescate',
            'modulacion_id' => $inspeccion->modulacion_id,
            'modulacion_item_id' => $inspeccion->modulacion_item_id,
            'placa' => $inspeccion->placa,
            'placa_adicional' => $inspeccion->modulacionItem?->placa_adicional,
            'centro' => $inspeccion->centro,
            'fecha' => $inspeccion->fecha->format('Y-m-d'),
            'tripulantes' => $this->tripulantesInspeccion($servicio, $inspeccion),
            'asignaciones_historial' => $inspeccion->asignaciones()
                ->with(['colaborador', 'evaluacion.evidencias'])
                ->get()
                ->map(fn (VehiculoInspeccion5sAsignacion $asignacion) => [
                    'colaborador' => $asignacion->colaborador?->nombre_completo ?? 'Colaborador',
                    'tipo' => $asignacion->tipo,
                    'estado' => $asignacion->evaluacion?->estado ?? 'pendiente',
                    'tiene_evidencia' => $asignacion->evaluacion?->evidencias->isNotEmpty() ?? false,
                    'asignado_en' => $asignacion->asignado_en?->format('Y-m-d H:i'),
                    'es_responsable_actual' => $asignacion->reemplazado_en === null
                        && $asignacion->evaluacion?->estado !== 'no_aplica',
                ])
                ->values()
                ->all(),
            'criterios' => $respuestas
                ->keyBy(fn (VehiculoInspeccion5sRespuesta $respuesta) => $this->claveCriterioPorOrden(
                    (int) ($respuesta->criterio?->orden ?? 0)
                ))
                ->map(fn ($criterio) => [
                    'resultado' => (bool) $criterio->resultado,
                    'accion_correctiva' => $criterio->accion_correctiva ?? '',
                ])
                ->all(),
            'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            'evidencias_existentes' => $evidencias
                ->map(fn (VehiculoInspeccion5sEvidencia $evidencia) => [
                    'path' => $evidencia->archivo_path,
                    'url' => Storage::url($evidencia->archivo_path),
                ])
                ->values()->all(),
            'responsable_nombre' => $evaluacion?->asignacion?->colaborador?->nombre_completo
                ?? $this->responsableNombre($inspeccion),
            'responsable_cedula' => $evaluacion?->asignacion?->colaborador?->cedula
                ?? $inspeccion->colaborador_cedula,
            'kilometraje_actual' => $evaluacion?->kilometraje_actual ?? $inspeccion->kilometraje_actual,
            'kilometraje_segunda_jornada' => $evaluacion?->kilometraje_segunda_jornada,
            'kilometraje_anterior' => $this->kilometrajeAnterior($servicio, $inspeccion),
            'firma_conductor_url' => $firmaConductor
                ? Storage::url($firmaConductor)
                : null,
            'nombre_firma_conductor' => $evaluacion?->asignacion?->colaborador?->nombre_completo
                ?? $inspeccion->colaborador_nombres
                ?? ($puedeFirmarConductor ? $request->user()->name : ''),
            'puede_firmar_conductor' => (bool) $puedeFirmarConductor,
            'observaciones_generales' => $evaluacion?->observaciones ?? $inspeccion->observaciones_generales ?? '',
            ...($esGestion ? [
                'firma_flota_url' => $firmaFlota
                    ? Storage::url($firmaFlota)
                    : null,
                'nombre_firma_flota' => $inspeccion->usuarioFlota?->name
                    ?? $evaluacion?->usuarioFlota?->name
                    ?? ($puedeFirmarFlota ? $request->user()->name : ''),
            ] : []),
            'puede_firmar_flota' => $puedeFirmarFlota,
            'es_colaborador' => ! $esGestion,
            'solo_lectura' => $soloLectura,
            'kilometraje_requerido' => mb_strtolower(trim((string) ($asignacion?->tipo ?? '')), 'UTF-8') !== 'rescate',
        ];
    }

    private function puedeEditarFirma(?string $firmaPath, int|string|null $firmanteId, int $usuarioId): bool
    {
        return $firmaPath === null
            || ($firmanteId !== null && (int) $firmanteId === $usuarioId);
    }

    private function puedeEditarFirmaConductor(
        Request $request,
        ?VehiculoInspeccion5s $inspeccion,
        ?VehiculoInspeccion5sEvaluacion $evaluacion = null
    ): bool {
        $colaborador = $this->colaboradorDelUsuario($request);
        $evaluacion ??= $inspeccion ? $this->evaluacionActual($inspeccion) : null;

        return $inspeccion !== null
            && $colaborador !== null
            && (int) ($evaluacion?->asignacion?->colaborador_id ?? $inspeccion->colaborador_id)
                === (int) $colaborador->id;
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