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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class Inspeccion5sController extends Controller
{
    private const ZONA = 'America/Bogota';

    private const PILARES = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'];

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
                $fecha
            ),
        };
    }

    // ── Guardar inspección ────────────────────────────────────────────────────

    public function store(Request $request, InspeccionService5s $servicio): RedirectResponse
    {
        $colaborador = $this->colaboradorObligatorio($request);
        $validated   = $request->validate($this->reglas(), $this->mensajes());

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

        $inspeccion = VehiculoInspeccion5s::create(
            collect($validated)
                ->only([
                    'modulacion_item_id',
                    'fecha',
                    'observaciones_generales',
                    ...$this->camposPilares(),
                ])
                ->merge([
                    // Se toma del item para que no pueda llegar una modulación ajena
                    'modulacion_id'       => $item->modulacion_id,
                    'placa'               => $placa,
                    'centro'              => $centro,
                    'colaborador_id'      => $colaborador->id,
                    'colaborador_nombres' => $this->nombreCompleto($colaborador),
                    'colaborador_cedula'  => $colaborador->cedula,
                    'evidencias'          => $this->guardarEvidencias($request, $placa),
                ])
                ->all()
        );

        return redirect()
            ->route('flota.inspecciones-5s.show', $inspeccion->id)
            ->with('success', "Inspección 5S del vehículo {$placa} registrada exitosamente.");
    }

    // ── Detalle de una inspección ─────────────────────────────────────────────

    public function show(Request $request, InspeccionService5s $servicio, int $id): Response
    {
        $inspeccion = VehiculoInspeccion5s::with(['modulacionItem.modulacion', 'colaborador'])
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
            ])
            ->values();
    }

    private function formulario(
        InspeccionService5s $servicio,
        Colaborador $colaborador,
        int $itemId,
        string $fecha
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

    private function camposPilares(): array
    {
        return collect(self::PILARES)
            ->flatMap(fn (string $s) => ["{$s}_ok", "{$s}_observacion"])
            ->all();
    }

    private function reglas(): array
    {
        return [
            'modulacion_id'           => ['required', 'integer', 'exists:modulaciones,id'],
            'modulacion_item_id'      => ['required', 'integer', 'exists:modulacion_items,id'],
            'fecha'                   => ['required', 'date_format:Y-m-d'],
            ...collect(self::PILARES)->flatMap(fn (string $s) => [
                "{$s}_ok"          => ['required', 'boolean'],
                "{$s}_observacion" => ['nullable', 'string', 'max:500'],
            ]),
            'observaciones_generales' => ['nullable', 'string', 'max:2000'],
            'evidencias'              => ['nullable', 'array', 'max:5'],
            'evidencias.*'            => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    private function mensajes(): array
    {
        return [
            'seiri_ok.required'    => 'Debe responder si el vehículo tiene solo los elementos necesarios.',
            'seiton_ok.required'   => 'Debe responder si cada elemento está en su lugar.',
            'seiso_ok.required'    => 'Debe responder si el vehículo está limpio.',
            'seiketsu_ok.required' => 'Debe responder si se mantienen los estándares.',
            'shitsuke_ok.required' => 'Debe responder si el colaborador aplica los estándares.',
        ];
    }

    // ── Helpers privados: utilidades ──────────────────────────────────────────

    private function hoy(): string
    {
        return now(self::ZONA)->toDateString();
    }

    private function nombreCompleto(Colaborador $colaborador): string
    {
        return trim("{$colaborador->nombres} {$colaborador->apellidos}");
    }

    // Retorna la fecha si tiene formato Y-m-d; en caso contrario, hoy en Colombia
    private function fechaValida(?string $fecha): string
    {
        return Str::match('/^\d{4}-\d{2}-\d{2}$/', (string) $fecha) ?: $this->hoy();
    }
}