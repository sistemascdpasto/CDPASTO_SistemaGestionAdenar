<?php

namespace App\Http\Controllers\Flota;

use App\Http\Controllers\Controller;
use App\Models\Flota\Vehiculo;
use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use App\Services\Flota\InspeccionService5s;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class Inspeccion5sController extends Controller
{
    private const ZONA = 'America/Bogota';

    private const ROLES_GESTION = ['Administrador', 'Flota'];

    private const CENTROS = ['UC', 'UD'];

    // ── Vista principal: vehículos asignados al colaborador ───────────────────

    public function index(Request $request, InspeccionService5s $servicio): Response
    {
        $colaborador = $this->colaboradorDelUsuario($request);
        $hoy         = $this->hoy();

        $props = match ($colaborador) {
            null    => [
                'vehiculos_asignados' => [],
                'sin_colaborador'     => true,
            ],
            default => [
                'vehiculos_asignados' => $this->vehiculosConEstado($servicio, $colaborador, $hoy),
                'sin_colaborador'     => false,
                'colaborador_nombre'  => $this->nombreCompleto($colaborador),
            ],
        };

        return Inertia::render('flota/inspecciones-5s/index', [
            ...$props,
            'fecha' => $hoy,
            'hoy'   => $hoy,
        ]);
    }

    // ── Formulario de nueva inspección ────────────────────────────────────────

    public function create(Request $request, InspeccionService5s $servicio): Response|RedirectResponse
    {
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

        $criterios = $inspeccion->criterios->keyBy('criterio')
            ->map(fn ($criterio) => [
                'resultado' => (bool) $criterio->resultado,
                'accion_correctiva' => $criterio->accion_correctiva ?? '',
            ])
            ->all();

        return Inertia::render('flota/inspecciones-5s/create', [
            'inspeccion_id' => $inspeccion->id,
            'modulacion_id' => $inspeccion->modulacion_id,
            'modulacion_item_id' => $inspeccion->modulacion_item_id,
            'placa' => $inspeccion->placa,
            'placa_adicional' => $inspeccion->modulacionItem?->placa_adicional,
            'centro' => $inspeccion->centro,
            'fecha' => $inspeccion->fecha->format('Y-m-d'),
            'tripulantes' => $inspeccion->modulacionItem
                ? $servicio->tripulantesDelItem($inspeccion->modulacionItem)
                : [],
            'criterios' => $criterios,
            'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            'observaciones_generales' => $inspeccion->observaciones_generales ?? '',
            'responsable_nombre' => $this->responsableNombre($inspeccion),
        ]);
    }

    // ── Actualizar inspección ─────────────────────────────────────────────────

    public function update(Request $request, InspeccionService5s $servicio, int $id): RedirectResponse
    {
        $inspeccion = VehiculoInspeccion5s::with('criterios')->findOrFail($id);
        $this->autorizarEdicion($request, $servicio, $inspeccion);
        $validated = $request->validate($this->reglas($request, true), $this->mensajes());

        $evidencias = $request->hasFile('evidencias')
            ? $this->guardarEvidencias($request, $inspeccion->placa)
            : $inspeccion->evidencias;

        DB::transaction(function () use ($inspeccion, $validated, $evidencias): void {
            $inspeccion->update([
                'observaciones_generales' => $validated['observaciones_generales'] ?? null,
                'evidencias' => $evidencias,
            ]);

            $this->guardarCriterios($inspeccion, $validated['criterios']);
        });

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "Inspección 5S del vehículo {$inspeccion->placa} actualizada exitosamente.");
    }

    // ── Guardar inspección ────────────────────────────────────────────────────

    public function store(Request $request, InspeccionService5s $servicio): RedirectResponse
    {
        $colaborador = $this->colaboradorObligatorio($request);
        $this->autorizarDiligenciamiento($colaborador);
        $validated = $request->validate($this->reglas($request), $this->mensajes());

        // Regla de fecha en el backend (no confiar solo en el frontend)
        throw_unless(
            $validated['fecha'] === $this->hoy(),
            ValidationException::withMessages([
                'fecha' => 'La inspección 5S solo puede registrarse el mismo día de la jornada.',
            ])
        );

        $this->autorizarAsignacion(
            $servicio,
            $colaborador,
            (int) $validated['modulacion_item_id'],
            $validated['fecha']
        );

        $item   = ModulacionItem::with('modulacion')->findOrFail($validated['modulacion_item_id']);
        $placa  = Str::of((string) $item->placa)->trim()->upper()->toString();
        $centro = $item->modulacion->centro
            ?? Vehiculo::where('placa', $placa)->value('centro')
            ?? '';

        $this->evitarDuplicado($placa, $validated['fecha'], $centro);

        $evidencias = $this->guardarEvidencias($request, $placa);

        $inspeccion = DB::transaction(function () use (
            $validated,
            $item,
            $placa,
            $centro,
            $colaborador,
            $evidencias
        ): VehiculoInspeccion5s {
            $inspeccion = VehiculoInspeccion5s::create(
                collect($validated)
                    ->only(['modulacion_item_id', 'fecha', 'observaciones_generales'])
                    ->merge([
                        // Se toma del item para que no pueda llegar una modulación ajena
                        'modulacion_id' => $item->modulacion_id,
                        'placa' => $placa,
                        'centro' => $centro,
                        'colaborador_id' => $colaborador->id,
                        'colaborador_nombres' => $this->nombreCompleto($colaborador),
                        'colaborador_cedula' => $colaborador->cedula,
                        'evidencias' => $evidencias,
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

        return Inertia::render('flota/inspecciones-5s/show', [
            'inspeccion' => [
                'id'                      => $inspeccion->id,
                'placa'                   => $inspeccion->placa,
                'fecha'                   => $inspeccion->fecha->format('Y-m-d'),
                'centro'                  => $inspeccion->centro,
                'colaborador_nombres'     => $inspeccion->colaborador_nombres,
                'colaborador_cedula'      => $inspeccion->colaborador_cedula,
                'cinco_s'                 => $inspeccion->cincoS(),
                'responsable_nombre'      => $this->responsableNombre($inspeccion),
                'puntaje'                 => $inspeccion->puntaje(),
                'porcentaje'              => $inspeccion->porcentaje(),
                'observaciones_generales' => $inspeccion->observaciones_generales,
                'evidencias'              => collect($inspeccion->evidencias)
                    ->map(fn (string $path) => Storage::url($path))
                    ->all(),
                'tripulantes'             => transform(
                    $inspeccion->modulacionItem,
                    fn (ModulacionItem $item) => $servicio->tripulantesDelItem($item),
                    []
                ),
                'created_at'              => $inspeccion->created_at?->format('Y-m-d H:i'),
            ],
            'puede_editar' => $this->usuarioPuedeEditar($request, $servicio, $inspeccion),
        ]);
    }

    // ── Historial paginado (solo Administrador / Flota) ───────────────────────

    public function historial(Request $request): Response
    {
        abort_unless(
            $this->esGestion($request),
            403,
            'Solo el personal de Flota o Administradores pueden acceder al historial.'
        );

        $fechaDesde = $request->input('fecha_desde', now(self::ZONA)->startOfMonth()->toDateString());
        $fechaHasta = $request->input('fecha_hasta', $this->hoy());
        $placa      = trim((string) $request->input('placa', ''));
        $centro     = $request->input('centro', '');

        $inspecciones = VehiculoInspeccion5s::query()
            ->with('criterios')
            ->whereDate('fecha', '>=', $fechaDesde)
            ->whereDate('fecha', '<=', $fechaHasta)
            ->when($placa !== '', fn ($q) => $q->where('placa', 'like', "%{$placa}%"))
            ->when(in_array($centro, self::CENTROS, true), fn ($q) => $q->where('centro', $centro))
            ->orderByDesc('fecha')
            ->orderBy('placa')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (VehiculoInspeccion5s $i) => [
                'id'                  => $i->id,
                'placa'               => $i->placa,
                'fecha'               => $i->fecha->format('Y-m-d'),
                'centro'              => $i->centro,
                'colaborador_nombres' => $i->colaborador_nombres,
                'puntaje'             => $i->puntaje(),
                'porcentaje'          => $i->porcentaje(),
            ]);

        return Inertia::render('flota/inspecciones-5s/historial', [
            'inspecciones' => $inspecciones,
            'filters'      => compact('fechaDesde', 'fechaHasta', 'placa', 'centro'),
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
            'Solo el conductor asignado durante la jornada o Flota/Administrador pueden editar esta inspección.'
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
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        string $hoy
    ): Collection {
        // Marca la jornada como vencida si pasó el día sin inspección
        return collect($servicio->vehiculosDelColaborador($colaborador, $hoy))
            ->map(fn (array $v) => [
                ...$v,
                'jornada_vencida' => ! $v['inspeccion_completada'] && $v['fecha'] < $hoy,
                'puede_diligenciar' => $this->esConductor($colaborador),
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
                'catalogo_criterios' => VehiculoInspeccion5s::catalogoCriterios(),
            ]),
        };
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

    private function guardarEvidencias(Request $request, string $placa): ?array
    {
        return collect($request->file('evidencias', []))
            ->map(fn (UploadedFile $archivo) => $archivo->store("flota/inspecciones-5s/{$placa}", 'public'))
            ->values()
            ->all() ?: null;
    }

    // ── Helpers privados: validación ──────────────────────────────────────────

    private function guardarCriterios(VehiculoInspeccion5s $inspeccion, array $criterios): void
    {
        foreach (VehiculoInspeccion5s::criterioKeys() as $criterio) {
            $resultado = (bool) $criterios[$criterio]['resultado'];

            $inspeccion->criterios()->updateOrCreate(
                ['criterio' => $criterio],
                [
                    'resultado' => $resultado,
                    'accion_correctiva' => $resultado
                        ? null
                        : trim((string) $criterios[$criterio]['accion_correctiva']),
                    'responsable_id' => Auth::id(),
                ]
            );
        }
    }

    private function reglas(Request $request, bool $edicion = false): array
    {
        $criterios = VehiculoInspeccion5s::criterioKeys();
        $reglas = [
            'criterios' => ['required', 'array:'.implode(',', $criterios)],
            'observaciones_generales' => ['nullable', 'string', 'max:2000'],
            'evidencias'              => ['nullable', 'array', 'max:5'],
            'evidencias.*'            => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];

        if (! $edicion) {
            $reglas += [
                'modulacion_id' => ['required', 'integer', 'exists:modulaciones,id'],
                'modulacion_item_id' => ['required', 'integer', 'exists:modulacion_items,id'],
                'fecha' => ['required', 'date_format:Y-m-d'],
            ];
        }

        foreach ($criterios as $criterio) {
            $reglas["criterios.{$criterio}"] = ['required', 'array:resultado,accion_correctiva'];
            $reglas["criterios.{$criterio}.resultado"] = ['required', 'boolean'];
            $reglas["criterios.{$criterio}.accion_correctiva"] = [
                'nullable',
                'string',
                'max:2000',
                Rule::requiredIf(fn () => ! $request->boolean("criterios.{$criterio}.resultado")),
            ];
        }

        return $reglas;
    }

    private function mensajes(): array
    {
        $mensajes = [];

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