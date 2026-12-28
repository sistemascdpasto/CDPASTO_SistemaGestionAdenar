<?php

namespace App\Http\Controllers\Flota;

use App\Exports\Flota\ActaTallerCompletaExport;
use App\Exports\Flota\ActaTallerExport;
use App\Http\Controllers\Controller;
use App\Models\Flota\ActaTaller;
use App\Models\Flota\ActaTallerNovedad;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Seguridad\Colaborador;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

class ActaTallerController extends Controller
{
    private const CENTROS = ['UC', 'UD'];

    // ── Helpers privados ──────────────────────────────────────────────────────

    private function centroSeleccionado(Request $request): string
    {
        return in_array($request->input('centro'), self::CENTROS, true)
            ? $request->input('centro')
            : 'UD';
    }

    private function placasPorCentro(string $centro): array
    {
        return Vehiculo::withTrashed()
            ->where('centro', $centro)
            ->orderBy('placa')
            ->pluck('placa')
            ->all();
    }

    private function vehiculosDisponibles(string $centro): array
    {
        return Vehiculo::query()
            ->where('centro', $centro)
            ->where('is_active', true)
            ->orderBy('placa')
            ->get(['id', 'placa'])
            ->map(fn (Vehiculo $vehiculo) => [
                'id' => $vehiculo->id,
                'placa' => $vehiculo->placa,
            ])
            ->all();
    }

    private function vehiculosPorCentro(string $centro): array
    {
        return Vehiculo::withTrashed()
            ->where('centro', $centro)
            ->orderBy('placa')
            ->get(['id', 'placa'])
            ->map(fn (Vehiculo $vehiculo) => [
                'id' => $vehiculo->id,
                'placa' => $vehiculo->placa,
            ])
            ->all();
    }

    private function actasPorCentro(string $centro): Builder
    {
        $vehiculos = Vehiculo::withTrashed()
            ->where('centro', $centro)
            ->get(['id', 'placa']);

        return ActaTaller::query()->where(function (Builder $query) use ($vehiculos): void {
            $query->whereIn('vehiculo_id', $vehiculos->pluck('id'))
                ->orWhere(function (Builder $legacyQuery) use ($vehiculos): void {
                    $legacyQuery->whereNull('vehiculo_id')
                        ->whereIn('placa', $vehiculos->pluck('placa'));
                });
        });
    }

    private function centroDelActa(ActaTaller $acta): string
    {
        $centro = $acta->vehiculo()->withTrashed()->value('centro');
        if ($centro === null && $acta->vehiculo_id === null) {
            $centro = Vehiculo::withTrashed()->where('placa', $acta->placa)->value('centro');
        }

        abort_unless(is_string($centro) && in_array($centro, self::CENTROS, true), 404);

        return $centro;
    }

    private function colaboradores(?string $centro = null): array
    {
        return Colaborador::select(['id', 'cedula', 'nombres', 'apellidos', 'cargo', 'celular_1'])
            ->where('is_active', true)
            ->when($centro !== null, fn ($query) => $query->where('centro', $centro))
            ->orderBy('nombres')
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'nombre_completo' => trim("{$c->nombres} {$c->apellidos}"),
                'cargo' => $c->cargo ?? '',
                'cedula' => $c->cedula ?? '',
                'celular' => $c->celular_1 ?? '',
            ])
            ->toArray();
    }

    private function validarVehiculoDisponible(
        int $vehiculoId,
        string $placa,
        string $campoError,
        ?int $actaId = null
    ): void
    {
        $actaPendienteExiste = ActaTaller::query()
            ->where(function (Builder $query) use ($vehiculoId, $placa): void {
                $query->where('vehiculo_id', $vehiculoId)
                    ->orWhere(function (Builder $legacyQuery) use ($placa): void {
                        $legacyQuery->whereNull('vehiculo_id')
                            ->where('placa', $placa);
                    });
            })
            ->where('estado_acta', '!=', ActaTaller::ESTADO_CERRADA)
            ->when($actaId !== null, fn ($query) => $query->where('id', '!=', $actaId))
            ->exists();

        if ($actaPendienteExiste) {
            throw ValidationException::withMessages([
                $campoError => $actaId === null
                    ? 'No se puede crear otra acta para este vehículo mientras la anterior no esté finalizada.'
                    : 'No se puede asignar este vehículo porque ya tiene un acta pendiente de finalizar.',
            ]);
        }
    }

    private function limpiarDetallesNovedades(array $novedades): array
    {
        foreach ($novedades as &$novedad) {
            foreach ([
                'sustitucion_componentes' => 'sustitucion_componentes_detalle',
                'ajustes_calibraciones' => 'ajustes_calibraciones_detalle',
                'prueba_funcionamiento' => 'prueba_funcionamiento_detalle',
            ] as $campo => $detalle) {
                if (! filter_var($novedad[$campo] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $novedad[$detalle] = null;
                }
            }
        }
        unset($novedad);

        return $novedades;
    }

    /**
     * Guarda los archivos adjuntados a una novedad puntual (campos
     * evidencias_novedad[{i}][] / etiquetas_novedad[{i}][] del formulario),
     * vinculándolas tanto a la novedad como al acta.
     */
    private function guardarEvidenciasNovedad(ActaTaller $acta, ActaTallerNovedad $novedad, Request $request, int $i): void
    {
        $archivos = $request->file("evidencias_novedad.{$i}", []);
        if (empty($archivos)) {
            return;
        }

        $etiquetas = $request->input("etiquetas_novedad.{$i}", []);

        foreach ($archivos as $ei => $file) {
            if (! $file) {
                continue;
            }

            $path = $file->store("actas-taller/evidencias/{$acta->id}", 'public');
            $nombreOriginal = basename(str_replace('\\', '/', $file->getClientOriginalName()));
            $novedad->evidencias()->create([
                'acta_taller_id' => $acta->id,
                'path' => $path,
                'etiqueta' => ($etiquetas[$ei] ?? null) ?: $nombreOriginal,
                'orden' => $ei,
            ]);
        }
    }

    private function formatActa(ActaTaller $acta): array
    {
        return [
            'id' => $acta->id,
            'numero_acta' => $acta->numero_acta,
            'vehiculo_id' => $acta->vehiculo_id,
            'placa' => $acta->placa,
            'fecha_entrega' => $acta->fecha_entrega?->format('Y-m-d H:i'),
            'fecha_entrega_raw' => $acta->fecha_entrega?->format('Y-m-d\TH:i'),
            'hora_entrega' => $acta->hora_entrega?->format('H:i'),
            'fecha_estimada_solucion' => $acta->fecha_estimada_solucion?->format('Y-m-d H:i'),
            'fecha_estimada_solucion_raw' => $acta->fecha_estimada_solucion?->format('Y-m-d\TH:i'),
            'fecha_cierre' => $acta->fecha_cierre?->format('Y-m-d H:i'),
            'kilometraje_entrada' => $acta->kilometraje_entrada,
            'taller' => $acta->taller,
            'motivo_ingreso' => $acta->motivo_ingreso,
            'quien_reporta' => $acta->quien_reporta,
            'colaborador_id' => $acta->colaborador_id,
            'colaborador' => $acta->colaborador ? [
                'nombre_completo' => trim("{$acta->colaborador->nombres} {$acta->colaborador->apellidos}"),
                'cargo' => $acta->colaborador->cargo ?? '',
            ] : null,
            'combustible' => $acta->combustible,
            'nombre_entrega' => $acta->nombre_entrega,
            'cargo_entrega' => $acta->cargo_entrega,
            'identificacion_entrega' => $acta->identificacion_entrega,
            'telefono_entrega' => $acta->telefono_entrega,
            'estado_acta' => $acta->estado_acta,
            'estado_label' => $acta->estado_label,
            'estado_color' => $acta->estado_color,
            'novedades' => $acta->novedades->map(fn ($n) => [
                'id' => $n->id,
                'titulo' => $n->titulo,
                'descripcion' => $n->descripcion,
                'categoria' => $n->categoria,
                'lugar_intervencion' => $n->lugar_intervencion,
                'sistemas_requieren_intervencion' => $n->sistemas_requieren_intervencion,
                'observacion_solucion' => $n->observacion_solucion,
                'prioridad' => $n->prioridad,
                'sustitucion_componentes' => $n->sustitucion_componentes,
                'sustitucion_componentes_detalle' => $n->sustitucion_componentes_detalle,
                'ajustes_calibraciones' => $n->ajustes_calibraciones,
                'ajustes_calibraciones_detalle' => $n->ajustes_calibraciones_detalle,
                'prueba_funcionamiento' => $n->prueba_funcionamiento,
                'prueba_funcionamiento_detalle' => $n->prueba_funcionamiento_detalle,
                'estado' => $n->estado,
                'responsable' => $n->responsable,
                'fecha_reporte' => $n->fecha_reporte?->format('Y-m-d'),
                'fecha_solucion' => $n->fecha_solucion?->format('Y-m-d'),
                'evidencias' => $n->evidencias->map(fn ($e) => [
                    'id' => $e->id,
                    'url' => $e->url,
                    'etiqueta' => $e->etiqueta,
                    'nombre' => $e->etiqueta ?: basename($e->path),
                ])->toArray(),
            ])->toArray(),
            // Solo evidencia general (sin novedad_id): la que pertenece a una
            // novedad puntual ya se muestra dentro de esa novedad arriba, no
            // queremos la misma foto repetida en dos secciones de la pantalla.
            'evidencias' => $acta->evidencias->whereNull('novedad_id')->values()->map(fn ($e) => [
                'id' => $e->id,
                'url' => $e->url,
                'etiqueta' => $e->etiqueta,
                'orden' => $e->orden,
            ])->toArray(),
            'firma_recibe'  => $acta->firma_recibe  ? Storage::disk('public')->url($acta->firma_recibe)  : null,
            'nombre_recibe' => $acta->nombre_recibe,
            'firma_entrega' => $acta->firma_entrega ? Storage::disk('public')->url($acta->firma_entrega) : null,
        ];
    }

    // ── index ─────────────────────────────────────────────────────────────────

    public function index(Request $request): Response
    {
        $centro = $this->centroSeleccionado($request);
        $actas = $this->actasPorCentro($centro)
            ->when($request->input('placa'), fn ($q, $v) => $q->where('placa', $v))
            ->when($request->input('estado'), fn ($q, $v) => $q->where('estado_acta', $v))
            ->when($request->input('desde'), fn ($q, $v) => $q->whereDate('fecha_entrega', '>=', $v))
            ->when($request->input('hasta'), fn ($q, $v) => $q->whereDate('fecha_entrega', '<=', $v))
            ->orderByDesc('id')
            ->paginate(20)
            ->through(fn ($a) => [
                'id' => $a->id,
                'numero_acta' => $a->numero_acta,
                'placa' => $a->placa,
                'taller' => $a->taller,
                'fecha_entrega' => $a->fecha_entrega?->format('d/m/Y H:i'),
                'fecha_cierre' => $a->fecha_cierre?->format('d/m/Y H:i'),
                'estado_acta' => $a->estado_acta,
                'estado_label' => $a->estado_label,
                'estado_color' => $a->estado_color,
            ]);

        return Inertia::render('flota/actas-taller/index', [
            'actas' => $actas,
            'vehiculos' => $this->placasPorCentro($centro),
            'filters' => [...$request->only(['placa', 'estado', 'desde', 'hasta']), 'centro' => $centro],
        ]);
    }

    // ── create ────────────────────────────────────────────────────────────────

    public function create(Request $request): Response
    {
        $user = $request->user();
        $user?->loadMissing('colaborador');
        $colaborador = $user?->colaborador;
        $centro = $this->centroSeleccionado($request);

        return Inertia::render('flota/actas-taller/create', [
            'vehiculos' => $this->vehiculosDisponibles($centro),
            'centro' => $centro,
            'numero_acta' => ActaTaller::generarNumero(),
            'fecha_actual' => now()->toDateString(),
            'hora_actual' => now()->format('H:i'),
            'usuario_nombre' => $user?->name ?? '',
            'usuario_identificacion' => $colaborador?->cedula ?? $user?->identification_number ?? '',
            'usuario_cargo' => $colaborador?->cargo ?? '',
            'usuario_telefono' => $colaborador?->celular_1 ?? '',
            'colaboradores' => $this->colaboradores($centro),
            'colaborador_actual_id' => $colaborador?->centro === $centro ? $colaborador->id : null,
        ]);
    }

    // ── store ─────────────────────────────────────────────────────────────────

    public function store(Request $request): RedirectResponse
    {
        $this->generarTitulosNovedades($request);
        $data = $request->validate([
            'centro' => ['required', Rule::in(self::CENTROS)],
            'vehiculo_id' => [
                'nullable',
                'required_without:placa',
                'integer',
                Rule::exists((new Vehiculo)->getTable(), 'id')->where(fn ($query) => $query
                    ->where('centro', $request->input('centro'))
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
            'placa' => [
                'nullable',
                'required_without:vehiculo_id',
                'string',
                'max:50',
                Rule::exists((new Vehiculo)->getTable(), 'placa')->where(fn ($query) => $query
                    ->where('centro', $request->input('centro'))
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
            'fecha_entrega' => ['nullable', 'required_without_all:fecha_ingreso,hora_ingreso', 'date'],
            'fecha_ingreso' => ['required_with:hora_ingreso', 'date_format:Y-m-d'],
            'hora_ingreso' => ['required_with:fecha_ingreso', 'date_format:H:i'],
            'fecha_estimada_solucion' => ['nullable', 'date'],
            'kilometraje_entrada' => ['nullable', 'integer', 'min:0'],
            'colaborador_id' => [
                'nullable',
                'integer',
                Rule::exists((new Colaborador)->getTable(), 'id')->where(fn ($query) => $query
                    ->where('centro', $request->input('centro'))
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
            'taller' => ['nullable', 'string', 'max:150'],
            'motivo_ingreso' => ['nullable', 'string', 'max:255'],
            'diagnostico_taller' => ['nullable', 'string'],
            'solucion_realizada' => ['nullable', 'string'],
            'estado_vehiculo' => ['nullable', 'array'],
            'inventario' => ['nullable', 'array'],
            'observaciones' => ['nullable', 'string'],
            'combustible' => ['nullable', 'integer', 'min:0', 'max:100'],
            'nombre_entrega' => ['nullable', 'string', 'max:120'],
            'nombre_recibe' => ['nullable', 'string', 'max:120'],
            'telefono_entrega' => ['nullable', 'string', 'max:30'],
            'cargo_recibe' => ['nullable', 'string', 'max:100'],
            'nombre_autorizacion' => ['nullable', 'string', 'max:120'],
            'cargo_autorizacion' => ['nullable', 'string', 'max:100'],
            'novedades' => ['nullable', 'array'],
            'novedades.*.titulo' => ['required_with:novedades', 'string', 'max:200'],
            'novedades.*.descripcion' => ['nullable', 'string'],
            'novedades.*.categoria' => ['nullable', 'string', 'max:100'],
            'novedades.*.lugar_intervencion' => ['nullable', 'string', 'max:150'],
            'novedades.*.sistemas_requieren_intervencion' => ['nullable', 'string'],
            'novedades.*.observacion_solucion' => ['nullable', 'string'],
            'novedades.*.sustitucion_componentes' => ['nullable', 'boolean'],
            'novedades.*.sustitucion_componentes_detalle' => ['nullable', 'required_if:novedades.*.sustitucion_componentes,1', 'string', 'max:2000'],
            'novedades.*.ajustes_calibraciones' => ['nullable', 'boolean'],
            'novedades.*.ajustes_calibraciones_detalle' => ['nullable', 'required_if:novedades.*.ajustes_calibraciones,1', 'string', 'max:2000'],
            'novedades.*.prueba_funcionamiento' => ['nullable', 'boolean'],
            'novedades.*.prueba_funcionamiento_detalle' => ['nullable', 'required_if:novedades.*.prueba_funcionamiento,1', 'string', 'max:2000'],
            'novedades.*.prioridad' => ['nullable', 'in:alta,media,baja'],
            'novedades.*.estado' => ['nullable', 'in:pendiente,en_revision,solucionado'],
            'novedades.*.responsable' => ['nullable', 'string', 'max:100'],
            'novedades.*.fecha_reporte' => ['nullable', 'date'],
            'novedades.*.fecha_solucion' => ['nullable', 'date'],
            'firma_entrega' => ['nullable'],
            'firma_recibe' => ['nullable'],
            'firma_autorizacion' => ['nullable'],
            'evidencias' => ['nullable', 'array'],
            'evidencias.*' => ['nullable', 'file', 'image', 'max:5120'],
            'evidencias_novedad' => ['nullable', 'array'],
            'evidencias_novedad.*' => ['array'],
            'evidencias_novedad.*.*' => ['nullable', 'file', 'mimes:pdf,xls,xlsx', 'max:5120'],
            'etiquetas_novedad' => ['nullable', 'array'],
            'etiquetas_novedad.*' => ['array'],
            'etiquetas_novedad.*.*' => ['nullable', 'string', 'max:100'],
        ]);

        $vehiculoSeleccionado = isset($data['vehiculo_id'])
            ? Vehiculo::query()->findOrFail($data['vehiculo_id'])
            : Vehiculo::query()->where('placa', $data['placa'])->firstOrFail();
        $campoPlaca = $request->filled('vehiculo_id') ? 'vehiculo_id' : 'placa';
        $this->validarVehiculoDisponible(
            $vehiculoSeleccionado->id,
            $vehiculoSeleccionado->placa,
            $campoPlaca
        );
        $data['vehiculo_id'] = $vehiculoSeleccionado->id;
        $data['placa'] = $vehiculoSeleccionado->placa;

        if (isset($data['fecha_ingreso'], $data['hora_ingreso'])) {
            $data['fecha_entrega'] = "{$data['fecha_ingreso']} {$data['hora_ingreso']}";
        }

        $data['novedades'] = $this->limpiarDetallesNovedades($data['novedades'] ?? []);
        $data['hora_entrega'] = $data['fecha_entrega'];

        $user = $request->user();
        $colaboradorUsuario = $user?->colaborador;
        $colaboradorSeleccionado = array_key_exists('colaborador_id', $data)
            ? (isset($data['colaborador_id']) ? Colaborador::query()->find($data['colaborador_id']) : null)
            : ($colaboradorUsuario?->centro === $data['centro'] ? $colaboradorUsuario : null);
        $data['colaborador_id'] = $colaboradorSeleccionado?->id;
        $data['quien_reporta'] = $user?->name;
        $data['nombre_entrega'] = $data['nombre_entrega'] ?? $user?->name;
        $data['cargo_entrega'] = $colaboradorUsuario?->cargo;
        $data['identificacion_entrega'] = $colaboradorUsuario?->cedula ?? $user?->identification_number;
        $data['telefono_entrega'] = $data['telefono_entrega'] ?? $colaboradorUsuario?->celular_1;

        $acta = DB::transaction(function () use ($data, $request) {
            $acta = ActaTaller::create([
                'numero_acta' => ActaTaller::generarNumero(),
                'vehiculo_id' => $data['vehiculo_id'],
                'placa' => $data['placa'],
                'fecha_entrega' => $data['fecha_entrega'],
                'hora_entrega' => $data['hora_entrega'],
                'fecha_estimada_solucion' => $data['fecha_estimada_solucion'] ?? null,
                'kilometraje_entrada' => $data['kilometraje_entrada'] ?? null,
                'taller' => $data['taller'] ?? null,
                'motivo_ingreso' => $data['motivo_ingreso'] ?? null,
                'colaborador_id' => $data['colaborador_id'] ?? null,
                'quien_reporta' => $data['quien_reporta'] ?? null,
                'diagnostico_taller' => $data['diagnostico_taller'] ?? null,
                'solucion_realizada' => $data['solucion_realizada'] ?? null,
                'estado_vehiculo' => $data['estado_vehiculo'] ?? null,
                'inventario' => $data['inventario'] ?? null,
                'observaciones' => $data['observaciones'] ?? null,
                'combustible' => $data['combustible'] ?? null,
                'nombre_entrega' => $data['nombre_entrega'] ?? null,
                'cargo_entrega' => $data['cargo_entrega'] ?? null,
                'identificacion_entrega' => $data['identificacion_entrega'] ?? null,
                'telefono_entrega' => $data['telefono_entrega'] ?? null,
                'nombre_recibe' => $data['nombre_recibe'] ?? null,
                'cargo_recibe' => $data['cargo_recibe'] ?? null,
                'nombre_autorizacion' => $data['nombre_autorizacion'] ?? null,
                'cargo_autorizacion' => $data['cargo_autorizacion'] ?? null,
                'estado_acta' => ActaTaller::ESTADO_EN_TALLER,
                'user_id' => $request->user()?->id,
            ]);

            foreach ($data['novedades'] ?? [] as $i => $nov) {
                $novedadCreada = $acta->novedades()->create([
                    'titulo' => $nov['titulo'],
                    'descripcion' => $nov['descripcion'] ?? null,
                    'categoria' => $nov['categoria'] ?? null,
                    'lugar_intervencion' => $nov['lugar_intervencion'] ?? null,
                    'sistemas_requieren_intervencion' => $nov['sistemas_requieren_intervencion'] ?? null,
                    'observacion_solucion' => $nov['observacion_solucion'] ?? null,
                    'prioridad' => $nov['prioridad'] ?? 'media',
                    'sustitucion_componentes' => $nov['sustitucion_componentes'] ?? null,
                    'sustitucion_componentes_detalle' => $nov['sustitucion_componentes_detalle'] ?? null,
                    'ajustes_calibraciones' => $nov['ajustes_calibraciones'] ?? null,
                    'ajustes_calibraciones_detalle' => $nov['ajustes_calibraciones_detalle'] ?? null,
                    'prueba_funcionamiento' => $nov['prueba_funcionamiento'] ?? null,
                    'prueba_funcionamiento_detalle' => $nov['prueba_funcionamiento_detalle'] ?? null,
                    'estado' => $nov['estado'] ?? 'pendiente',
                    'responsable' => $nov['responsable'] ?? null,
                    'fecha_reporte' => $nov['fecha_reporte'] ?? now()->toDateString(),
                    'fecha_solucion' => $nov['fecha_solucion'] ?? null,
                    'orden' => $i,
                ]);

                $this->guardarEvidenciasNovedad($acta, $novedadCreada, $request, $i);
            }

            foreach (['firma_entrega', 'firma_recibe', 'firma_autorizacion'] as $campo) {
                $valor = $request->input($campo);
                if ($valor && str_starts_with($valor, 'data:image')) {
                    $path = $this->guardarFirmaBase64($valor, "actas-taller/firmas/{$acta->id}");
                    $acta->update([$campo => $path]);
                }
            }

            if ($request->hasFile('evidencias')) {
                foreach ($request->file('evidencias') as $i => $file) {
                    $path = $file->store("actas-taller/evidencias/{$acta->id}", 'public');
                    $acta->evidencias()->create([
                        'path' => $path,
                        'etiqueta' => $request->input("etiquetas_evidencia.{$i}"),
                        'orden' => $i,
                    ]);
                }
            }

            return $acta;
        });

        return to_route('flota.actas-taller.show', $acta)
            ->with('status', "Acta {$acta->numero_acta} creada en estado pendiente.")
            ->with('acta_creada', true);
    }

    // ── show ──────────────────────────────────────────────────────────────────

    public function show(Request $request, ActaTaller $actasTaller): Response
    {
        $centro = $this->centroDelActa($actasTaller);
        $actasTaller->load(['novedades.evidencias', 'evidencias', 'colaborador']);

        return Inertia::render('flota/actas-taller/show', [
            'acta' => $this->formatActa($actasTaller),
            'colaboradores' => $this->colaboradores(),
            'vehiculos' => $this->vehiculosPorCentro($centro),
            'centro' => $centro,
            'acta_creada' => (bool) session('acta_creada', false),
            'editar' => $request->boolean('editar')
                && in_array($actasTaller->estado_acta, [
                    ActaTaller::ESTADO_EN_TALLER,
                    ActaTaller::ESTADO_CERRADA,
                ], true),
        ]);
    }

    // ── update ────────────────────────────────────────────────────────────────

    public function update(Request $request, ActaTaller $actasTaller): RedirectResponse
    {
        $centro = $this->centroDelActa($actasTaller);

        $this->generarTitulosNovedades($request);
        $data = $request->validate([
            'vehiculo_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists((new Vehiculo)->getTable(), 'id')->where('centro', $centro),
            ],
            'placa' => [
                'sometimes',
                'string',
                'max:50',
                Rule::exists((new Vehiculo)->getTable(), 'placa')->where('centro', $centro),
            ],
            'fecha_entrega' => ['sometimes', 'date'],
            'fecha_estimada_solucion' => ['nullable', 'date'],
            'fecha_cierre' => ['nullable', 'date'],
            'kilometraje_entrada' => ['nullable', 'integer', 'min:0'],
            'kilometraje_salida' => ['nullable', 'integer', 'min:0'],
            'taller' => ['nullable', 'string', 'max:150'],
            'motivo_ingreso' => ['nullable', 'string', 'max:255'],
            'colaborador_id' => [
                'nullable',
                'integer',
                Rule::exists((new Colaborador)->getTable(), 'id')->where(fn ($query) => $query
                    ->where('centro', $centro)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')),
            ],
            'quien_reporta' => ['nullable', 'string', 'max:150'],
            'diagnostico_taller' => ['nullable', 'string'],
            'solucion_realizada' => ['nullable', 'string'],
            'estado_vehiculo' => ['nullable', 'array'],
            'inventario' => ['nullable', 'array'],
            'observaciones' => ['nullable', 'string'],
            'observacion_cierre' => ['nullable', 'string'],
            'combustible' => ['nullable', 'integer', 'min:0', 'max:100'],
            'nombre_entrega' => ['nullable', 'string', 'max:120'],
            'cargo_entrega' => ['nullable', 'string', 'max:100'],
            'nombre_recibe' => ['nullable', 'string', 'max:120'],
            'identificacion_entrega' => ['nullable', 'string', 'max:30'],
            'telefono_entrega' => ['nullable', 'string', 'max:30'],
            'cargo_recibe' => ['nullable', 'string', 'max:100'],
            'nombre_autorizacion' => ['nullable', 'string', 'max:120'],
            'cargo_autorizacion' => ['nullable', 'string', 'max:100'],
            'estado_acta' => ['nullable', Rule::in(
                $actasTaller->estado_acta === ActaTaller::ESTADO_CANCELADA
                    ? [ActaTaller::ESTADO_EN_TALLER, ActaTaller::ESTADO_CERRADA, ActaTaller::ESTADO_CANCELADA]
                    : [ActaTaller::ESTADO_EN_TALLER, ActaTaller::ESTADO_CERRADA]
            )],
            'novedades' => ['nullable', 'array'],
            'novedades.*.id' => ['nullable', 'integer'],
            'novedades.*.titulo' => ['required_with:novedades', 'string', 'max:200'],
            'novedades.*.descripcion' => ['nullable', 'string'],
            'novedades.*.categoria' => ['nullable', 'string', 'max:100'],
            'novedades.*.lugar_intervencion' => ['nullable', 'string', 'max:150'],
            'novedades.*.sistemas_requieren_intervencion' => ['nullable', 'string'],
            'novedades.*.observacion_solucion' => ['nullable', 'string'],
            'novedades.*.sustitucion_componentes' => ['nullable', 'boolean'],
            'novedades.*.sustitucion_componentes_detalle' => ['nullable', 'required_if:novedades.*.sustitucion_componentes,1', 'string', 'max:2000'],
            'novedades.*.ajustes_calibraciones' => ['nullable', 'boolean'],
            'novedades.*.ajustes_calibraciones_detalle' => ['nullable', 'required_if:novedades.*.ajustes_calibraciones,1', 'string', 'max:2000'],
            'novedades.*.prueba_funcionamiento' => ['nullable', 'boolean'],
            'novedades.*.prueba_funcionamiento_detalle' => ['nullable', 'required_if:novedades.*.prueba_funcionamiento,1', 'string', 'max:2000'],
            'novedades.*.prioridad' => ['nullable', 'in:alta,media,baja'],
            'novedades.*.estado' => ['nullable', 'in:pendiente,en_revision,solucionado'],
            'novedades.*.responsable' => ['nullable', 'string', 'max:100'],
            'novedades.*.fecha_reporte' => ['nullable', 'date'],
            'novedades.*.fecha_solucion' => ['nullable', 'date'],
            'evidencias_nuevas' => ['nullable', 'array'],
            'evidencias_nuevas.*' => ['nullable', 'file', 'image', 'max:5120'],
            'evidencias_novedad' => ['nullable', 'array'],
            'evidencias_novedad.*' => ['array'],
            'evidencias_novedad.*.*' => ['nullable', 'file', 'mimes:pdf,xls,xlsx', 'max:5120'],
            'etiquetas_novedad' => ['nullable', 'array'],
            'etiquetas_novedad.*' => ['array'],
            'etiquetas_novedad.*.*' => ['nullable', 'string', 'max:100'],
        ]);
        if (array_key_exists('novedades', $data)) {
            $data['novedades'] = $this->limpiarDetallesNovedades($data['novedades'] ?? []);
        }
        if (array_key_exists('vehiculo_id', $data) || array_key_exists('placa', $data)) {
            $vehiculoSeleccionado = array_key_exists('vehiculo_id', $data)
                ? Vehiculo::withTrashed()->where('centro', $centro)->findOrFail($data['vehiculo_id'])
                : Vehiculo::withTrashed()->where('centro', $centro)->where('placa', $data['placa'])->firstOrFail();
            $campoPlaca = $request->exists('vehiculo_id') ? 'vehiculo_id' : 'placa';
            $this->validarVehiculoDisponible(
                $vehiculoSeleccionado->id,
                $vehiculoSeleccionado->placa,
                $campoPlaca,
                $actasTaller->id
            );
            $data['vehiculo_id'] = $vehiculoSeleccionado->id;
            $data['placa'] = $vehiculoSeleccionado->placa;
        }

        // Si el acta se cierra sin traer fecha_cierre, se completa
        // con "ahora" — de lo contrario queda con fecha_cierre en null pero
        // ya no "en_taller", lo que hace imposible saber cuándo dejó de
        // ocupar al vehículo/carreta (afecta el reporte de disponibilidad).
        if (($data['estado_acta'] ?? null) === ActaTaller::ESTADO_CERRADA
            && empty($data['fecha_cierre'])) {
            $data['fecha_cierre'] = now();
        }

        DB::transaction(function () use ($data, $request, $actasTaller) {
            $actasTaller->fill($data)->save();

            if (array_key_exists('novedades', $data)) {
                $ids = [];
                foreach ($data['novedades'] ?? [] as $i => $nov) {
                    $reg = $actasTaller->novedades()->updateOrCreate(
                        ['id' => $nov['id'] ?? null],
                        [
                            'titulo' => $nov['titulo'],
                            'descripcion' => $nov['descripcion'] ?? null,
                            'categoria' => $nov['categoria'] ?? null,
                            'lugar_intervencion' => $nov['lugar_intervencion'] ?? null,
                            'sistemas_requieren_intervencion' => $nov['sistemas_requieren_intervencion'] ?? null,
                            'observacion_solucion' => $nov['observacion_solucion'] ?? null,
                            'prioridad' => $nov['prioridad'] ?? 'media',
                            'sustitucion_componentes' => $nov['sustitucion_componentes'] ?? null,
                            'sustitucion_componentes_detalle' => $nov['sustitucion_componentes_detalle'] ?? null,
                            'ajustes_calibraciones' => $nov['ajustes_calibraciones'] ?? null,
                            'ajustes_calibraciones_detalle' => $nov['ajustes_calibraciones_detalle'] ?? null,
                            'prueba_funcionamiento' => $nov['prueba_funcionamiento'] ?? null,
                            'prueba_funcionamiento_detalle' => $nov['prueba_funcionamiento_detalle'] ?? null,
                            'estado' => $nov['estado'] ?? 'pendiente',
                            'responsable' => $nov['responsable'] ?? null,
                            'fecha_reporte' => $nov['fecha_reporte'] ?? null,
                            'fecha_solucion' => $nov['fecha_solucion'] ?? null,
                            'orden' => $i,
                        ]
                    );
                    $ids[] = $reg->id;

                    $this->guardarEvidenciasNovedad($actasTaller, $reg, $request, $i);
                }
                $actasTaller->novedades()->whereNotIn('id', $ids)->delete();
            }

            foreach (['firma_entrega', 'firma_recibe', 'firma_autorizacion'] as $campo) {
                $valor = $request->input($campo);
                if ($valor && str_starts_with($valor, 'data:image')) {
                    $path = $this->guardarFirmaBase64($valor, "actas-taller/firmas/{$actasTaller->id}");
                    $actasTaller->update([$campo => $path]);
                }
            }

            if ($request->hasFile('evidencias_nuevas')) {
                $offset = $actasTaller->evidencias()->count();
                foreach ($request->file('evidencias_nuevas') as $i => $file) {
                    $path = $file->store("actas-taller/evidencias/{$actasTaller->id}", 'public');
                    $actasTaller->evidencias()->create([
                        'path' => $path,
                        'etiqueta' => $request->input("etiquetas_nuevas.{$i}"),
                        'orden' => $offset + $i,
                    ]);
                }
            }
        });

        return back()->with('status', 'Acta actualizada correctamente.');
    }

    private function generarTitulosNovedades(Request $request): void
    {
        $novedades = $request->input('novedades');
        if (! is_array($novedades)) {
            return;
        }

        foreach ($novedades as &$novedad) {
            if (! is_array($novedad)) {
                continue;
            }

            $descripcion = $novedad['descripcion'] ?? null;
            if (! is_string($descripcion)) {
                continue;
            }

            $descripcion = trim($descripcion);
            if ($descripcion !== '') {
                $novedad['titulo'] = Str::limit($descripcion, 200, '');
            }
        }
        unset($novedad);

        $request->merge(['novedades' => $novedades]);
    }

    // ── exportarExcel ─────────────────────────────────────────────────────────

    public function exportarExcel(Request $request)
    {
        $centro = $this->centroSeleccionado($request);
        $actas = $this->queryExport($request, $centro)->get();

        return Excel::download(
            new ActaTallerExport($actas),
            "actas-taller-{$centro}-".now()->format('Y-m-d').'.xlsx'
        );
    }

    // ── exportarPdf (lista, con filtros) ─────────────────────────────────────

    public function exportarPdf(Request $request)
    {
        $centro = $this->centroSeleccionado($request);
        $actas = $this->queryExport($request, $centro)->get();

        return Pdf::loadView('flota.actas-taller-pdf', ['actas' => $actas])
            ->setPaper('a4', 'landscape')
            ->download("actas-taller-{$centro}-".now()->format('Y-m-d').'.pdf');
    }

    public function exportarActaExcel(ActaTaller $actasTaller)
    {
        $centro = $this->centroDelActa($actasTaller);
        $actasTaller->load(['novedades.evidencias', 'evidencias', 'colaborador']);

        return Excel::download(
            new ActaTallerCompletaExport($actasTaller, $centro),
            "acta-{$actasTaller->numero_acta}.xlsx"
        );
    }

    // ── exportarActaPdf (una sola acta por número) ────────────────────────────

    public function exportarActaPdf(ActaTaller $actasTaller)
    {
        $centro = $this->centroDelActa($actasTaller);
        $actasTaller->load(['novedades.evidencias', 'evidencias', 'colaborador']);

        return Pdf::loadView('flota.acta-taller-pdf', [
            'acta' => $actasTaller,
            'centro' => $centro,
        ])
            ->setPaper('letter', 'portrait')
            ->download('acta-'.$actasTaller->numero_acta.'.pdf');
    }

    // ── Query compartida para exports ─────────────────────────────────────────

    private function queryExport(Request $request, string $centro)
    {
        return $this->actasPorCentro($centro)
            ->with(['novedades'])
            ->when($request->input('placa'), fn ($q, $v) => $q->where('placa', $v))
            ->when($request->input('estado'), fn ($q, $v) => $q->where('estado_acta', $v))
            ->when($request->input('desde'), fn ($q, $v) => $q->whereDate('fecha_entrega', '>=', $v))
            ->when($request->input('hasta'), fn ($q, $v) => $q->whereDate('fecha_entrega', '<=', $v))
            ->latest('fecha_entrega');
    }

    // ── destroy ───────────────────────────────────────────────────────────────

    public function destroy(ActaTaller $actasTaller): RedirectResponse
    {
        $centro = $this->centroDelActa($actasTaller);
        $actasTaller->delete();

        return to_route('flota.actas-taller.index', ['centro' => $centro])
            ->with('status', 'Acta eliminada.');
    }

    // ── destroyEvidencia ──────────────────────────────────────────────────────

    public function destroyEvidencia(ActaTaller $actasTaller, int $evidencia): RedirectResponse
    {
        $ev = $actasTaller->evidencias()->findOrFail($evidencia);
        Storage::disk('public')->delete($ev->path);
        $ev->delete();

        return back()->with('status', 'Fotografía eliminada.');
    }

    // ── dashboard ─────────────────────────────────────────────────────────────

    public function dashboard(Request $request): Response
    {
        $centro = $this->centroSeleccionado($request);
        $desde = $request->input('desde', now()->startOfMonth()->toDateString());
        $hasta = $request->input('hasta', now()->toDateString());
        $placas = $this->placasPorCentro($centro);
        $validated = $request->validate([
            'placa' => ['nullable', 'string', Rule::in($placas)],
        ]);
        $placa = $validated['placa'] ?? null;

        $actas = $this->actasPorCentro($centro)
            ->when($placa, fn ($query, $value) => $query->where('placa', $value))
            ->whereDate('fecha_entrega', '>=', $desde)
            ->whereDate('fecha_entrega', '<=', $hasta)
            ->get();

        $actasFinalizadas = $actas->where('estado_acta', ActaTaller::ESTADO_CERRADA);
        $vehiculosEnTaller = $actas
            ->where('estado_acta', ActaTaller::ESTADO_EN_TALLER)
            ->pluck('placa')
            ->unique()
            ->count();
        $tiemposFinalizacion = $actasFinalizadas
            ->filter(fn ($acta) => $acta->fecha_entrega && $acta->fecha_cierre)
            ->map(fn ($acta) => $acta->fecha_entrega->diffInMinutes($acta->fecha_cierre) / 1440);
        $tiempoPromedio = $tiemposFinalizacion->avg();
        $pct = $actas->isNotEmpty()
            ? round($actasFinalizadas->count() / $actas->count() * 100)
            : 0;

        $actasPorMes = $actas
            ->groupBy(fn ($acta) => $acta->fecha_entrega->format('Y-m'))
            ->sortKeys()
            ->map(fn ($grupo, $mes) => ['mes' => $mes, 'total' => $grupo->count()])
            ->values();

        $actasPorEstado = $actas
            ->groupBy('estado_acta')
            ->map(fn ($grupo) => [
                'estado' => $grupo->first()->estado_label,
                'total' => $grupo->count(),
            ])
            ->values();

        $placasConsultadas = $actas
            ->pluck('placa')
            ->map(fn ($valor) => mb_strtoupper(trim($valor)))
            ->unique()
            ->values()
            ->all();
        $conductoresPorPlaca = $this->conductoresPorPlacaEnPeriodo($centro, $placasConsultadas, $desde, $hasta);

        $vehiculosMasActas = $actas
            ->groupBy('placa')
            ->map(function ($grupo, $placa) use ($conductoresPorPlaca) {
                return [
                    'placa' => $placa,
                    'total' => $grupo->count(),
                    'actas' => $grupo
                        ->sortByDesc('fecha_entrega')
                        ->map(fn (ActaTaller $acta) => [
                            'id' => $acta->id,
                            'numero_acta' => $acta->numero_acta,
                            'fecha_entrega' => $acta->fecha_entrega?->format('d/m/Y H:i'),
                            'motivo_ingreso' => $acta->motivo_ingreso,
                        ])
                        ->values(),
                    'conductores' => $conductoresPorPlaca[mb_strtoupper(trim($placa))] ?? [],
                ];
            })
            ->sortByDesc(fn ($v) => $v['actas'][0]['fecha_entrega'] ?? '')
            ->take(5)->values();

        $tallerMejorTiempo = $actasFinalizadas
            ->filter(fn ($acta) => $acta->taller && $acta->fecha_entrega && $acta->fecha_cierre)
            ->groupBy('taller')
            ->map(fn ($grupo, $taller) => [
                'taller' => $taller,
                'promedio' => round((float) $grupo
                    ->avg(fn ($acta) => $acta->fecha_entrega->diffInMinutes($acta->fecha_cierre) / 1440), 1),
            ])
            ->sortBy('promedio')->first();

        return Inertia::render('flota/actas-taller/dashboard', [
            'kpis' => [
                'vehiculos_en_taller' => $vehiculosEnTaller,
                'actas_creadas' => $actas->count(),
                'actas_finalizadas' => $actasFinalizadas->count(),
                'pct_cumplimiento' => $pct,
                'tiempo_promedio' => round((float) $tiempoPromedio, 1),
                'taller_mejor' => $tallerMejorTiempo,
            ],
            'actas_por_mes' => $actasPorMes,
            'actas_por_estado' => $actasPorEstado,
            'vehiculos_mas_actas' => $vehiculosMasActas,
            'vehiculos' => $placas,
            'filters' => compact('desde', 'hasta', 'centro', 'placa'),
        ]);
    }

    private function conductoresPorPlacaEnPeriodo(string $centro, array $placas, string $desde, string $hasta): array
    {
        if ($placas === []) {
            return [];
        }

        $modulaciones = Modulacion::query()
            ->whereDate('fecha', '>=', $desde)
            ->whereDate('fecha', '<=', $hasta)
            ->where(fn ($query) => $query
                ->where('centro', $centro)
                ->orWhere(fn ($legacy) => $legacy
                    ->whereNull('centro')
                    ->whereHas('items', fn ($items) => $items
                        ->whereIn(DB::raw('UPPER(TRIM(placa))'), $placas)
                    )
                )
            )
            ->with(['items' => fn ($items) => $items
                ->whereIn(DB::raw('UPPER(TRIM(placa))'), $placas)
                ->select(['id', 'modulacion_id', 'placa', 'tripulacion'])
            ])
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get(['id', 'fecha', 'centro']);

        $conductores = [];

        foreach ($modulaciones as $modulacion) {
            foreach ($modulacion->items as $item) {
                $placa = mb_strtoupper(trim((string) $item->placa));
                $responsable = $item->responsableDeReparto();
                $nombre = trim((string) ($responsable['nombres'] ?? ''));

                if ($nombre === '') {
                    continue;
                }

                $identificador = trim((string) ($responsable['cedula'] ?? ''));
                $identificador = $identificador !== ''
                    ? $identificador
                    : trim((string) ($responsable['colaborador_id'] ?? ''));
                $clave = $identificador !== ''
                    ? 'id:'.$identificador
                    : 'nombre:'.mb_strtolower($nombre);

                $conductores[$placa][$clave] ??= $nombre;
            }
        }

        return array_map('array_values', $conductores);
    }

    // ── Firma base64 → storage ────────────────────────────────────────────────

    private function guardarFirmaBase64(string $base64, string $carpeta): string
    {
        [$meta, $datos] = explode(',', $base64, 2);
        $ext = str_contains($meta, 'png') ? 'png' : 'jpg';
        $name = uniqid('firma_', true).".{$ext}";
        $path = "{$carpeta}/{$name}";
        Storage::disk('public')->put($path, base64_decode($datos));

        return $path;
    }
}
