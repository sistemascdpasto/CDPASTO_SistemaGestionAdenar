<?php

namespace App\Http\Controllers\Gente;

use App\Enums\Role;
use App\Exports\Gente\ColaboradoresExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Gente\ProrrogarContratoRequest;
use App\Http\Requests\Gente\StoreColaboradorRequest;
use App\Http\Requests\Gente\UpdateColaboradorPaso1Request;
use App\Http\Requests\Gente\UpdateColaboradorPaso2Request;
use App\Http\Requests\Gente\UpdateColaboradorPaso3Request;
use App\Http\Requests\Gente\UpdateColaboradorPaso4Request;
use App\Http\Requests\Gente\UpdateColaboradorRequest;
use App\Models\Gente\Cargo;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\OpcionCatalogo;
use App\Models\Gente\TipoDocumento;
use App\Models\Seguridad\Alerta;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorCargo;
use App\Models\Seguridad\Entrenamiento;
use App\Models\User;
use App\Services\Gente\ActualizarColaboradorPaso3Service;
use App\Services\Gente\ContratoVigenciaService;
use App\Services\Seguridad\CargoHistorialService;
use App\Services\Seguridad\ColaboradorAutoprovisionService;
use App\Services\Seguridad\ColaboradorCatalogoService;
use App\Services\Seguridad\IndiceRiesgoCalculator;
use App\Support\Gente\ColaboradorPaso3Policy;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ColaboradorController extends Controller
{
    private const DIAS_ALERTA_LICENCIA = 365;

    private const MENSAJE_FINALIZADO = 'El contrato ya fue finalizado y no se puede modificar.';

    private const OTROS_PASO1 = [
        'tipo_documento' => ['tipo_documento', 'tipo_documento_otro_label'],
        'eps' => ['eps', 'eps_otro'],
        'afp' => ['afp', 'afp_otro'],
        'arl' => ['arl', 'arl_otro'],
        'estado_civil' => ['estado_civil', 'estado_civil_otro'],
    ];

    private const OTROS_PASO3 = [
        'tipo_contrato' => ['tipo_contrato', 'tipo_contrato_otro'],
        'area' => ['area', 'area_otro'],
        'centro' => ['centro', 'centro_otro'],
        'centro_trabajo' => ['centro_trabajo', 'centro_trabajo_otro'],
    ];

    /* -----------------------------------------------------------------
     |  Listado
     | ----------------------------------------------------------------- */

    public function index(Request $request, ColaboradorCatalogoService $catalogos): Response
    {
        $search = $request->string('search')->trim()->toString();
        $registro = $request->string('registro')->trim()->toString();
        $estado = $request->string('estado')->trim()->toString();
        $areaSeleccionada = $request->string('area')->trim()->toString();
        $sinArea = $areaSeleccionada === '__sin_area__';
        $area = $sinArea ? '' : (OpcionCatalogo::normalizarArea($areaSeleccionada) ?? '');
        $cargo = $request->string('cargo')->trim()->toString();
        $centro = $request->string('centro')->trim()->toString();
        $eps = $request->string('eps')->trim()->toString();
        $arl = $request->string('arl')->trim()->toString();
        $fechaIngresoDesde = $request->string('fecha_ingreso_desde')->trim()->toString();
        $fechaIngresoHasta = $request->string('fecha_ingreso_hasta')->trim()->toString();
        $vencimientoContrato = $request->string('vencimiento_contrato')->trim()->toString();
        $licenciaVencimiento = $request->string('licencia_vencimiento')->trim()->toString();
        $perPage = in_array((int) $request->input('per_page'), [10, 25, 50, 100, 200])
            ? (int) $request->input('per_page')
            : 15;

        // Mismo umbral que la alerta de HU03: "próximos a vencer" significa lo mismo en ambos lados.
        $ahora = now();
        $limiteProximoVencer = $ahora->copy()->addDays((int) config('gente.dias_alerta_vencimiento_contrato'));
        $limiteProximoVencerLicencia = $ahora->copy()->addDays(self::DIAS_ALERTA_LICENCIA);

        $colaboradores = Colaborador::query()
            ->select([
                'id', 'cedula', 'nombres', 'apellidos', 'area', 'cargo', 'centro',
                'celular_1', 'codigo_qr_skap', 'correo', 'direccion', 'centro_trabajo',
                'eps', 'eps_otro', 'arl', 'arl_otro', 'fecha_ingreso_empresa', 'tipo_padrino',
                'imagen', 'is_active', 'estado_registro', 'wizard_step',
                'fecha_vencimiento_licencia',
            ])
            ->withExists(['prorrogas as tiene_finalizacion' => fn ($query) => $query
                ->where('tipo', 'finalizacion')
                ->where((new Colaborador)->qualifyColumn('is_active'), false)])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('nombres', 'like', "%{$search}%")
                ->orWhere('apellidos', 'like', "%{$search}%")
                ->orWhere('cedula', 'like', "%{$search}%")
                ->orWhereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$search}%"])
                ->orWhereRaw("CONCAT(apellidos, ' ', nombres) LIKE ?", ["%{$search}%"])))
            ->when(
                $registro === 'borrador',
                fn ($query) => $query->where('estado_registro', 'borrador'),
                fn ($query) => $query->when($registro !== 'todos', fn ($query) => $query->completos()),
            )
            ->when(in_array($estado, ['activo', 'inactivo'], true), fn ($query) => $query->where('is_active', $estado === 'activo'))
            ->when($sinArea, fn ($query) => $query->where(fn ($query) => $query->whereNull('area')->orWhere('area', '')))
            ->when($area !== '', fn ($query) => $query->where('area', $area))
            ->where(array_filter(compact('cargo', 'centro', 'eps', 'arl'), fn (string $valor) => $valor !== ''))
            ->when($fechaIngresoDesde !== '', fn ($query) => $query->whereDate('fecha_ingreso_empresa', '>=', $fechaIngresoDesde))
            ->when($fechaIngresoHasta !== '', fn ($query) => $query->whereDate('fecha_ingreso_empresa', '<=', $fechaIngresoHasta))
            ->when($vencimientoContrato !== '', fn ($query) => $this->filtrarVencimientoContrato($query, $vencimientoContrato, $ahora, $limiteProximoVencer))
            ->when($licenciaVencimiento !== '', fn ($query) => $this->filtrarVencimientoLicencia($query, $licenciaVencimiento, $ahora, $limiteProximoVencerLicencia))
            ->orderBy('nombres')
            ->paginate($perPage)
            ->withQueryString();

        $resumen = $this->resumen($ahora, $limiteProximoVencer, $limiteProximoVencerLicencia);

        return Inertia::render('gente/colaboradores/index', [
            'colaboradores' => $colaboradores,
            'resumen' => $resumen,
            'filters' => [
                'search' => $search,
                'registro' => $registro,
                'estado' => $estado,
                'area' => $sinArea ? '__sin_area__' : $area,
                'cargo' => $cargo,
                'centro' => $centro,
                'eps' => $eps,
                'arl' => $arl,
                'fecha_ingreso_desde' => $fechaIngresoDesde,
                'fecha_ingreso_hasta' => $fechaIngresoHasta,
                'vencimiento_contrato' => $vencimientoContrato,
                'licencia_vencimiento' => $licenciaVencimiento,
                'per_page' => (string) $perPage,
            ],
            'borradoresCount' => $resumen['borradores'],
            'catalogos' => $this->catalogos($catalogos),
        ]);
    }

    private function filtrarVencimientoContrato(Builder $query, string $filtro, CarbonInterface $ahora, CarbonInterface $limite): Builder
    {
        return match ($filtro) {
            'vencidos' => $query->sinFinalizacionConfirmada()
                ->whereNotNull('fecha_retiro_empresa')
                ->where('fecha_retiro_empresa', '<', $ahora),
            'proximos' => $query->sinFinalizacionConfirmada()
                ->whereNotNull('fecha_retiro_empresa')
                ->whereBetween('fecha_retiro_empresa', [$ahora, $limite]),
            'vigentes' => $query
                ->where(fn ($query) => $query->whereNull('fecha_retiro_empresa')->orWhere('fecha_retiro_empresa', '>', $limite))
                ->sinFinalizacionConfirmada(),
            default => $query,
        };
    }

    private function filtrarVencimientoLicencia(Builder $query, string $filtro, CarbonInterface $ahora, CarbonInterface $limite): Builder
    {
        $query = $query->whereNotNull('fecha_vencimiento_licencia');

        return match ($filtro) {
            'vencidas' => $query->where('fecha_vencimiento_licencia', '<', $ahora->toDateString()),
            'proximas' => $query->whereBetween('fecha_vencimiento_licencia', [$ahora->toDateString(), $limite->toDateString()]),
            default => $query,
        };
    }

    /**
     * Resumen global (siempre sobre todos los registros, sin filtros activos).
     * Antes eran 10 consultas; ahora son 3.
     *
     * @return array<string, int>
     */
    private function resumen(CarbonInterface $ahora, CarbonInterface $limiteContrato, CarbonInterface $limiteLicencia): array
    {
        $hoy = $ahora->toDateString();
        $limiteLic = $limiteLicencia->toDateString();

        $condiciones = [
            'activos' => 'is_active = 1',
            'inactivos' => 'is_active = 0',
            'area_operativa' => "area = 'OPERATIVA'",
            'area_administrativa' => "area = 'ADMINISTRATIVA'",
            'licencias_proximas' => "fecha_vencimiento_licencia BETWEEN '{$hoy}' AND '{$limiteLic}'",
            'licencias_vencidas' => "fecha_vencimiento_licencia < '{$hoy}'",
        ];

        $general = Colaborador::completos()->toBase()
            ->selectRaw(collect($condiciones)
                ->map(fn (string $condicion, string $alias) => "COUNT(CASE WHEN {$condicion} THEN 1 END) AS {$alias}")
                ->prepend('COUNT(*) AS total')
                ->implode(', '))
            ->first();

        $contratos = Colaborador::completos()->sinFinalizacionConfirmada()->toBase()
            ->whereNotNull('fecha_retiro_empresa')
            ->selectRaw(
                'COUNT(CASE WHEN fecha_retiro_empresa < ? THEN 1 END) AS contratos_vencidos, '
                .'COUNT(CASE WHEN fecha_retiro_empresa BETWEEN ? AND ? THEN 1 END) AS contratos_proximos',
                [$ahora, $ahora, $limiteContrato],
            )
            ->first();

        return [
            'total' => (int) $general->total,
            'activos' => (int) $general->activos,
            'inactivos' => (int) $general->inactivos,
            'borradores' => Colaborador::where('estado_registro', 'borrador')->count(),
            'area_operativa' => (int) $general->area_operativa,
            'area_administrativa' => (int) $general->area_administrativa,
            'contratos_proximos' => (int) $contratos->contratos_proximos,
            'contratos_vencidos' => (int) $contratos->contratos_vencidos,
            'licencias_proximas' => (int) $general->licencias_proximas,
            'licencias_vencidas' => (int) $general->licencias_vencidas,
        ];
    }

    /* -----------------------------------------------------------------
     |  Wizard: crear / editar
     | ----------------------------------------------------------------- */

    public function create(ColaboradorCatalogoService $catalogos): Response
    {
        return Inertia::render('gente/colaboradores/wizard/index', [
            'colaborador' => null,
            'currentStep' => 1,
            'catalogos' => $this->catalogos($catalogos),
        ]);
    }

    /**
     * Paso 1 del wizard: crea el colaborador como borrador. Los pasos
     * siguientes se completan sobre este mismo registro vía wizard().
     */
    public function store(StoreColaboradorRequest $request, ColaboradorAutoprovisionService $autoprovision): RedirectResponse
    {
        $data = $this->prepararPaso1($request->validated());

        if ($request->hasFile('imagen')) {
            $data['imagen'] = $request->file('imagen')->store('colaboradores', 'private');
        }

        if (empty($data['user_id'])) {
            $data['user_id'] = $autoprovision->provisionar($data['cedula'], $data['nombres'], $data['apellidos'], $data['correo'] ?? null)->id;
        }

        $colaborador = Colaborador::create([
            ...$data,
            'is_active' => $request->boolean('is_active', true),
            'estado_registro' => 'borrador',
            'wizard_step' => 1,
        ]);

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::paso1());

        return to_route('gente.colaboradores.wizard', $colaborador);
    }

    /**
     * Muestra el wizard sobre un colaborador existente: retoma un borrador
     * donde se quedó, o permite revisar/editar cualquier paso de uno completo
     * (esta es también la vista de "editar").
     */
    public function wizard(
        Request $request,
        Colaborador $colaborador,
        ColaboradorCatalogoService $catalogos,
        ContratoVigenciaService $contratoVigencia,
    ): Response|RedirectResponse {
        $estadoSolicitado = $request->has('estado_solicitado')
            ? $request->boolean('estado_solicitado')
            : (bool) $colaborador->is_active;

        if ($colaborador->tieneFinalizacionConfirmada() && ! $estadoSolicitado) {
            return to_route('gente.colaboradores.show', $colaborador)
                ->with('status', 'El colaborador tiene el contrato finalizado y no se puede editar.');
        }

        // Un borrador arranca en el siguiente paso sin completar; uno completo,
        // en el Paso 1 para revisar desde el principio.
        $siguienteStepPorDefecto = $colaborador->estado_registro === 'completo'
            ? 1
            : min(max(1, (int) $colaborador->wizard_step) + 1, 4);
        $currentStep = min(max((int) $request->integer('paso', $siguienteStepPorDefecto), 1), 4);
        $fechaLimiteNuevoContrato = $contratoVigencia
            ->fechaLimiteNuevoContrato($colaborador)
            ?->toDateString();
        $esReingresoSolicitado = ! $colaborador->is_active
            && $estadoSolicitado
            && $colaborador->contratos()->exists();

        return Inertia::render('gente/colaboradores/wizard/index', [
            'colaborador' => [
                ...$this->colaboradorArrayConFechasSimples($colaborador),
                ...$this->documentPaths($colaborador),
            ],
            'currentStep' => $currentStep,
            'esReingreso' => $esReingresoSolicitado
                || $colaborador->tieneFinalizacionConfirmada()
                || $colaborador->esReingreso(),
            'fechaLimiteNuevoContrato' => $fechaLimiteNuevoContrato,
            'estadoSolicitado' => $estadoSolicitado,
            'catalogos' => $this->catalogos($catalogos),
            'historialCargos' => $this->historial($colaborador->cargos(), [
                'id', 'cargo', 'area', 'perfil_nombre', 'perfil', 'fecha_inicio', 'fecha_fin', 'estado',
            ]),
            'historialContratos' => $this->historialContratos($colaborador),
            'usuarios' => $this->usuariosVinculables($colaborador),
        ]);
    }

    /**
     * "Editar" reutiliza el mismo wizard que crear (ver wizard()).
     */
    public function edit(
        Request $request,
        Colaborador $colaborador,
        ColaboradorCatalogoService $catalogos,
        ContratoVigenciaService $contratoVigencia,
    ): Response|RedirectResponse {
        return $this->wizard($request, $colaborador, $catalogos, $contratoVigencia);
    }

    public function updatePaso1(UpdateColaboradorPaso1Request $request, Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        $data = $this->prepararImagen($request, $colaborador, $this->prepararPaso1($request->validated()));

        $colaborador->update([...$data, 'wizard_step' => max((int) $colaborador->wizard_step, 1)]);

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::paso1());

        return to_route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 2]);
    }

    public function updatePaso2(UpdateColaboradorPaso2Request $request, Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        $colaborador->update([
            ...Arr::except($request->validated(), ColaboradorDocumentoCampos::paso2()),
            'wizard_step' => max((int) $colaborador->wizard_step, 2),
        ]);

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::paso2());

        return to_route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 3]);
    }

    public function updatePaso3(
        UpdateColaboradorPaso3Request $request,
        Colaborador $colaborador,
        ActualizarColaboradorPaso3Service $actualizarPaso3,
    ): RedirectResponse {
        $estadoSolicitado = $request->boolean('is_active', (bool) $colaborador->is_active);
        $cambioEstado = ColaboradorPaso3Policy::cambiaEstado($colaborador, $estadoSolicitado);
        $this->authorize(
            $cambioEstado
                ? ($estadoSolicitado ? 'reenterContract' : 'finalizeContract')
                : 'updateContract',
            $colaborador,
        );
        $this->autorizarContratosEditados($colaborador, $request->input('contratos_editados'));

        if ($colaborador->is_active) {
            $this->asegurarEditable($colaborador);
        } else {
            abort_unless(
                $cambioEstado && $estadoSolicitado,
                403,
                'El reingreso requiere un contrato anterior y una fecha de inicio válida.',
            );
        }

        $data = $this->resolverOtros(Arr::except($request->validated(), ['is_active']), self::OTROS_PASO3);

        $info = $actualizarPaso3->ejecutar($colaborador, $data, $estadoSolicitado, $request->user()?->id);

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::paso3());

        if ($cambioEstado) {
            return to_route('gente.colaboradores.show', $colaborador)->with('status', $estadoSolicitado
                ? 'Colaborador activado con un nuevo contrato y cargo registrados.'
                : 'Contrato finalizado y colaborador desactivado.');
        }

        if ($request->input('redirect_to') === 'contratos') {
            return to_route('gente.contratos.show', ['colaborador' => $colaborador])
                ->with('status', $info ?? 'Contrato actualizado correctamente.');
        }

        $redirect = to_route('gente.colaboradores.wizard', ['colaborador' => $colaborador, 'paso' => 4]);

        return $info ? $redirect->with('status', $info) : $redirect;
    }

    public function updatePaso4(UpdateColaboradorPaso4Request $request, Colaborador $colaborador): RedirectResponse
    {
        $this->autorizarDocumentosContractuales($request, $colaborador, ColaboradorDocumentoCampos::paso4());
        // Para el paso 4 (archivos digitales) solo se bloquea si el contrato está
        // formalmente finalizado; la inactividad no impide actualizar documentos.
        $this->asegurarNoFinalizado($colaborador);

        $data = Arr::except($request->validated(), ColaboradorDocumentoCampos::paso4());

        // Las categorías de licencia son un arreglo JSON. Se asigna de forma explícita
        // porque un arreglo vacío enviado por FormData no llega al servidor: así
        // deseleccionar todas las categorías también queda persistido.
        $colaborador->update([
            ...$data,
            'licencia_conduccion_categorias' => $data['licencia_conduccion_categorias'] ?? [],
            'estado_registro' => 'completo',
            'wizard_step' => 4,
        ]);

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::paso4());

        return to_route('gente.colaboradores.show', $colaborador)->with('status', 'Colaborador registrado correctamente.');
    }

    public function update(
        UpdateColaboradorRequest $request,
        Colaborador $colaborador,
        CargoHistorialService $cargoHistorial,
        ColaboradorAutoprovisionService $autoprovision,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $this->autorizarDocumentosContractuales($request, $colaborador, ColaboradorDocumentoCampos::todas());
        $this->asegurarEditable($colaborador);

        $data = Arr::except($request->validated(), ColaboradorDocumentoCampos::todas());
        $datosContrato = Arr::only($data, [
            'fecha_ingreso_empresa',
            'fecha_retiro_empresa',
            'tipo_contrato',
            'tipo_contrato_otro',
        ]);
        $data = Arr::except($data, array_keys($datosContrato));

        if ($datosContrato) {
            $atributosContrato = [];
            foreach ([
                'fecha_ingreso_empresa' => 'fecha_inicio',
                'fecha_retiro_empresa' => 'fecha_fin',
                'tipo_contrato' => 'tipo_contrato',
                'tipo_contrato_otro' => 'tipo_contrato_otro',
            ] as $origen => $destino) {
                if (array_key_exists($origen, $datosContrato)) {
                    $atributosContrato[$destino] = $datosContrato[$origen];
                }
            }
            $contratoVigencia->guardarContratoActual($colaborador, $atributosContrato);
        }

        $cargo = $data['cargo'] ?? null;
        $cargoFechaInicio = $data['cargo_fecha_inicio'] ?? null;
        unset($data['cargo'], $data['cargo_fecha_inicio']);

        $colaborador->update($this->prepararImagen($request, $colaborador, $data));

        // Reglas del historial de cargos: misma lógica central que usa el wizard.
        $info = $cargoHistorial->registrarCambio($colaborador, $cargo, $cargoFechaInicio);

        if ($usuario = $colaborador->user_id ? User::find($colaborador->user_id) : null) {
            $autoprovision->sincronizarCorreo($usuario, $data['correo'] ?? null);
        }

        $this->storeDocuments($request, $colaborador, ColaboradorDocumentoCampos::todas());

        return to_route('gente.colaboradores.index')->with('status', $info ?? 'Colaborador actualizado correctamente.');
    }

    /* -----------------------------------------------------------------
     |  Detalle, exportación y borrado
     | ----------------------------------------------------------------- */

    public function show(Colaborador $colaborador, IndiceRiesgoCalculator $calculator): Response
    {
        $documentos = $this->documentPaths($colaborador);

        return Inertia::render('gente/colaboradores/show', [
            'colaborador' => [
                ...$this->colaboradorArrayConFechasSimples($colaborador),
                ...$documentos,
                'tiene_finalizacion' => $colaborador->tieneFinalizacionConfirmada(),
            ],
            'indiceRiesgo' => $calculator->calcular($colaborador),
            'documentoGrupos' => config('gente.documentos_colaborador.grupos'),
            'documentoFields' => config('gente.documentos_colaborador.documentos'),
            'pruebas' => $colaborador->pruebasAlcoholemia()
                ->with('alcoholimetro:id,codigo')
                ->latest('fecha_hora')->limit(25)->get(),
            'condicionesSalud' => $colaborador->condicionesSalud()
                ->latest('fecha_hora')->limit(25)->get(),
            'evaluacionesMedicas' => $colaborador->evaluacionesMedicas()
                ->with('conceptoAptitud:id,nombre')
                ->latest('fecha_evaluacion')->limit(25)->get(),
            'llamadosAtencion' => $colaborador->llamadosAtencion()
                ->with('registradoPor:id,name')
                ->latest('fecha_hora')->limit(25)->get()
                ->map(fn ($llamado) => [
                    ...$llamado->toArray(),
                    'path' => $llamado->path
                        ? route('gente.colaboradores.llamados-atencion.documento', [
                            'colaborador' => $colaborador,
                            'llamado' => $llamado,
                        ], false)
                        : null,
                ]),
            'entrenamientos' => $colaborador->entrenamientos()
                ->with(['entrenamiento:id,nombre', 'registradoPor:id,name'])
                ->orderByDesc('fecha_registro')->orderByDesc('hora_registro')
                ->limit(50)->get(),
            'entrenamientosCatalogo' => Entrenamiento::orderBy('nombre')->get(['id', 'nombre']),
            'certificadosAprendizaje' => [
                'escuelaPilotos' => ! empty($documentos['documento_escuela_pilotos']),
                'brigadista' => ! empty($documentos['documento_certificado_brigadista']),
            ],
        ]);
    }

    /**
     * Exporta el listado completo de colaboradores a Excel.
     */
    public function exportar(): BinaryFileResponse
    {
        return Excel::download(new ColaboradoresExport, 'colaboradores-'.now()->format('Y-m-d').'.xlsx');
    }

    /**
     * Exporta la hoja de vida del colaborador como PDF.
     */
    public function exportarPdf(Colaborador $colaborador): \Illuminate\Http\Response
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('gente.colaborador-pdf', ['colaborador' => $colaborador])
            ->setPaper('a4', 'portrait')
            ->download('hoja-de-vida-'.str($colaborador->nombre_completo)->slug().'.pdf');
    }

    public function destroy(Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        // Se recogen las rutas antes de borrar y los archivos se eliminan solo si el registro se borró.
        $rutas = collect(ColaboradorDocumentoCampos::todas())
            ->map(fn (string $campo) => $colaborador->{$campo})
            ->merge($colaborador->documentos->pluck('path'))
            ->filter(fn ($ruta) => is_string($ruta) && $ruta !== '')
            ->all();
        $rutaImagen = $colaborador->imagen;

        $colaborador->delete();
        Storage::disk('private')->delete($rutas);
        $this->eliminarArchivoPrivado($rutaImagen);

        return to_route('gente.colaboradores.index')->with('status', 'Colaborador eliminado correctamente.');
    }

    /* -----------------------------------------------------------------
     |  Foto y documentos
     | ----------------------------------------------------------------- */

    public function updateFoto(Request $request, Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        $request->validate(
            ['imagen' => ['required', 'image', 'max:15360']],
            ['imagen.max' => 'La fotografía no puede superar los 15 MB.'],
        );

        $this->eliminarArchivoPrivado($colaborador->imagen);
        $colaborador->update(['imagen' => $request->file('imagen')->store('colaboradores', 'private')]);

        return back()->with('status', 'Foto actualizada correctamente.');
    }

    public function destroyFoto(Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        $this->eliminarArchivoPrivado($colaborador->imagen);
        $colaborador->update(['imagen' => null]);

        return back()->with('status', 'Foto eliminada correctamente.');
    }

    public function descargarFoto(Request $request, Colaborador $colaborador): StreamedResponse
    {
        $this->asegurarAccesoArchivoColaborador($request, $colaborador);
        abort_unless($colaborador->imagen && Storage::disk('private')->exists($colaborador->imagen), 404);

        return Storage::disk('private')->response($colaborador->imagen, basename($colaborador->imagen));
    }

    public function descargarDocumento(Request $request, Colaborador $colaborador, int $documento): StreamedResponse
    {
        $this->asegurarAccesoArchivoColaborador($request, $colaborador);
        $registro = $colaborador->documentos()->findOrFail($documento);
        abort_unless($registro->path && Storage::disk('private')->exists($registro->path), 404);

        return Storage::disk('private')->response(
            $registro->path,
            $registro->nombre_original ?: basename($registro->path),
        );
    }

    public function descargarDocumentoLegacy(Request $request, Colaborador $colaborador, string $campo): StreamedResponse
    {
        $this->asegurarAccesoArchivoColaborador($request, $colaborador);
        abort_unless(
            in_array($campo, ColaboradorDocumentoCampos::todas(), true)
            && in_array($campo, $colaborador->getFillable(), true)
            && ! in_array($campo, ColaboradorDocumentoCampos::contractuales(), true),
            404,
        );

        $path = $colaborador->getAttribute($campo);
        abort_unless(is_string($path) && Storage::disk('private')->exists($path), 404);

        return Storage::disk('private')->response($path, basename($path));
    }

    public function descargarDocumentoLlamado(Request $request, Colaborador $colaborador, int $llamado): StreamedResponse
    {
        $this->asegurarAccesoArchivoColaborador($request, $colaborador);
        $registro = $colaborador->llamadosAtencion()->findOrFail($llamado);
        abort_unless($registro->path && Storage::disk('private')->exists($registro->path), 404);

        return Storage::disk('private')->response($registro->path, basename($registro->path));
    }

    public function destroyDocumento(Colaborador $colaborador, int $documento): RedirectResponse
    {
        $documento = $colaborador->documentos()->whereKey($documento)->firstOrFail();
        $esContractual = in_array($documento->campo, ColaboradorDocumentoCampos::contractuales(), true);
        if ($esContractual) {
            $this->authorize('deleteContract', [$colaborador, $documento->contrato]);
        } else {
            $this->asegurarEditable($colaborador);
        }

        DB::transaction(function () use ($documento): void {
            if (! $documento->delete()) {
                throw new \RuntimeException('No fue posible eliminar el registro del documento.');
            }
        });

        if ($esContractual) {
            $this->registrarCorreccionDocumentoContrato($colaborador, $documento->id, 'eliminar');
        }

        return back()->with('status', 'Documento eliminado y conservado para recuperación.');
    }

    /**
     * Elimina el archivo guardado en una columna directa del colaborador (documentos no contractuales:
     * cédula, licencia, carnet, etc.). Los documentos contractuales no se manejan aquí.
     */
    public function destroyDocumentoLegacy(Colaborador $colaborador, string $campo): RedirectResponse
    {
        abort_unless(
            in_array($campo, ColaboradorDocumentoCampos::todas(), true)
            && in_array($campo, $colaborador->getFillable(), true)
            && ! in_array($campo, ColaboradorDocumentoCampos::contractuales(), true),
            404,
        );

        $this->asegurarEditable($colaborador);

        $path = $colaborador->getAttribute($campo);

        if (! is_string($path) || $path === '') {
            return back()->with('status', 'El archivo ya fue eliminado.');
        }

        DB::transaction(function () use ($colaborador, $campo): void {
            $colaborador->setAttribute($campo, null);

            if (! $colaborador->save()) {
                throw new \RuntimeException('No fue posible eliminar el registro del documento.');
            }
        });

        $this->eliminarArchivoPrivado($path);

        return back()->with('status', 'Documento eliminado permanentemente.');
    }

    /* -----------------------------------------------------------------
     |  Historial de cargos
     | ----------------------------------------------------------------- */

    public function updateCargo(
        Request $request,
        Colaborador $colaborador,
        $cargo,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse
    {
        $cargoModel = $this->resolverCargo($colaborador, $cargo) ?? abort(404);

        abort_if((int) $cargoModel->colaborador_id !== (int) $colaborador->id, 403);
        $this->authorize('updateContractCargo', [$colaborador, $cargoModel]);

        if (is_string($request->input('area'))) {
            $request->merge(['area' => OpcionCatalogo::normalizarArea($request->input('area'))]);
        }

        $validated = $request->validate([
            'cargo' => ['required', 'string', 'max:100'],
            'area' => ['required', Rule::in(OpcionCatalogo::opcionesDe('area'))],
            'perfil_nombre' => ['nullable', 'string', 'max:150'],
            'perfil' => ['nullable', 'string'],
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['nullable', 'date', 'after_or_equal:fecha_inicio'],
            'estado' => ['nullable', 'string', 'in:ACTIVO,INACTIVO'],
        ]);

        $fechaInicioNueva = Carbon::parse($validated['fecha_inicio'])->toDateString();
        $fechaFinNueva = filled($validated['fecha_fin'] ?? null)
            ? Carbon::parse($validated['fecha_fin'])->toDateString()
            : null;
        $fechasCambian = $fechaInicioNueva !== $cargoModel->fecha_inicio?->toDateString()
            || $fechaFinNueva !== $cargoModel->fecha_fin?->toDateString();

        if ($fechasCambian) {
            $contrato = $contratoVigencia->contratoParaFechaCargo($colaborador, $fechaInicioNueva);
            if (! $contrato) {
                throw ValidationException::withMessages([
                    'fecha_inicio' => 'La fecha del cargo debe estar dentro de la vigencia del contrato o de una prórroga.',
                ]);
            }

            $fechaMaxima = $contratoVigencia->fechaFinMaximaHistorialCargo($contrato);
            if ($fechaFinNueva && $fechaMaxima && Carbon::parse($fechaFinNueva)->greaterThan($fechaMaxima)) {
                throw ValidationException::withMessages([
                    'fecha_fin' => 'La fecha fin del historial no puede superar la fecha límite aplicable del contrato.',
                ]);
            }
        }

        $cargoNombre = mb_strtoupper(trim($validated['cargo']), 'UTF-8');
        $relacionCambio = $cargoNombre !== $cargoModel->cargo || $validated['area'] !== $cargoModel->area;

        if ($relacionCambio && Cargo::where('nombre', $cargoNombre)->where('area', $validated['area'])->doesntExist()) {
            throw ValidationException::withMessages([
                'cargo' => 'El cargo no está asociado al área seleccionada. Verifique la relación en Configuración de catálogos.',
            ]);
        }

        $this->registrarCorreccionCargo($colaborador, $cargoModel, 'actualizar', $validated);
        $cargoModel->update($validated);

        if ($cargoModel->estado === 'ACTIVO') {
            $this->sincronizarCargoColaborador($colaborador, $cargoModel);
        }

        return back()->with('status', 'Registro de cargo actualizado correctamente.');
    }

    public function destroyCargo(Colaborador $colaborador, $cargo): RedirectResponse
    {
        if (! $cargoModel = $this->resolverCargo($colaborador, $cargo)) {
            return back()->with('status', 'Registro de cargo eliminado.');
        }

        abort_if((int) $cargoModel->colaborador_id !== (int) $colaborador->id, 403);
        $this->authorize('deleteContractCargo', [$colaborador, $cargoModel]);

        $eraActivo = $cargoModel->estado === 'ACTIVO';

        $this->registrarCorreccionCargo($colaborador, $cargoModel, 'eliminar');
        $cargoModel->delete();

        // Si se eliminó el cargo activo, se reactiva el más reciente que quede.
        if ($eraActivo) {
            $anterior = $colaborador->cargos()->where('estado', 'INACTIVO')->latest('fecha_inicio')->first();

            if ($anterior) {
                $anterior->update(['estado' => 'ACTIVO', 'fecha_fin' => null]);
                $this->sincronizarCargoColaborador($colaborador, $anterior);
            } else {
                $colaborador->update(['cargo' => null]);
            }
        }

        return back()->with('status', 'Registro de cargo eliminado.');
    }

    /* -----------------------------------------------------------------
     |  Contratos: prórroga, finalización y activación
     | ----------------------------------------------------------------- */

    /**
     * Prorroga o finaliza el contrato de un colaborador: actualiza fecha_retiro_empresa,
     * registra el historial y marca como atendidas las alertas de retiro pendientes.
     */
    public function prorrogarContrato(
        ProrrogarContratoRequest $request,
        Colaborador $colaborador,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $datos = $request->validated();
        $tipo = $datos['tipo'] ?? 'prorroga';
        $esFinalizacion = $tipo === 'finalizacion';

        $colaborador->is_active || ! $esFinalizacion
            ? $this->asegurarEditable($colaborador)
            : $this->asegurarNoFinalizado($colaborador);

        $usuarioId = $request->user()->id;
        $nuevaFechaRetiro = $request->date('fecha_retiro_empresa');
        $archivo = $request->file('documento');
        $documento = $archivo ? [
            'documento_path' => $archivo->store('colaboradores/prorrogas', 'private'),
            'documento_nombre' => $archivo->getClientOriginalName(),
        ] : [];

        DB::transaction(function () use ($colaborador, $datos, $tipo, $esFinalizacion, $usuarioId, $nuevaFechaRetiro, $documento, $contratoVigencia): void {
            $colaborador = Colaborador::query()->lockForUpdate()->findOrFail($colaborador->id);
            $contratoActual = $contratoVigencia->contratoActual($colaborador);
            $contratoDestino = $esFinalizacion
                ? (! empty($datos['contrato_id'])
                    ? $colaborador->contratos()->find($datos['contrato_id'])
                    : $contratoActual)
                : $this->resolverContratoDestino(
                    $colaborador,
                    $datos,
                    $contratoActual,
                    $nuevaFechaRetiro,
                    $usuarioId,
                    $contratoVigencia,
                );

            if (! $contratoDestino) {
                throw ValidationException::withMessages([
                    'contrato_id' => $esFinalizacion
                        ? 'Debe existir un contrato registrado para poder finalizarlo.'
                        : 'Debe existir un contrato registrado para asociar esta prórroga.',
                ]);
            }

            // Fecha anterior propia de la secuencia de este contrato.
            $fechaAnteriorSecuencia = $this->fechaFinSecuencia($contratoDestino)?->toDateString()
                ?? $colaborador->fecha_retiro_empresa?->toDateString();

            if ($esFinalizacion) {
                collect([$contratoDestino, $contratoActual])
                    ->filter()
                    ->unique('id')
                    ->values()
                    ->each(fn (ColaboradorContrato $contrato, int $index) => $contratoVigencia->finalizarContrato(
                        $colaborador,
                        $contrato,
                        $nuevaFechaRetiro,
                        $datos['observaciones'] ?? null,
                        $index === 0 ? $usuarioId : null,
                        [
                            'registrado_por' => $usuarioId,
                            'fecha_anterior' => $fechaAnteriorSecuencia ?? $nuevaFechaRetiro,
                            'observaciones' => $datos['observaciones'] ?? null,
                            ...$documento,
                        ],
                    ));
            } else {
                $contratoVigencia->agregarProrroga($colaborador, [
                    'registrado_por' => $usuarioId,
                    'fecha_anterior' => $fechaAnteriorSecuencia ?? $nuevaFechaRetiro,
                    'fecha_inicio' => $datos['fecha_inicio_prorroga'] ?? null,
                    'fecha_nueva' => $nuevaFechaRetiro,
                    'tipo' => $tipo,
                    'observaciones' => $datos['observaciones'] ?? null,
                    ...$documento,
                ], $contratoDestino);
            }

            // Atiende todas las alertas de retiro pendientes de este colaborador.
            Alerta::query()
                ->where('colaborador_id', $colaborador->id)
                ->where('tipo', 'retiro_proximo')
                ->where('atendida', false)
                ->update(['atendida' => true, 'atendida_por' => $usuarioId, 'atendida_en' => now()]);
        });

        return back()->with('status', 'Contrato actualizado correctamente.');
    }

    /**
     * La transición de estado se completa en el paso 3 del wizard para
     * exigir el contrato y el cargo correspondientes.
     */
    public function toggleActivo(Colaborador $colaborador): RedirectResponse
    {
        $estadoSolicitado = ! $colaborador->is_active;
        $this->authorize($estadoSolicitado ? 'reenterContract' : 'finalizeContract', $colaborador);

        return to_route('gente.colaboradores.edit', [
            'colaborador' => $colaborador,
            'paso' => 3,
            'estado_solicitado' => $estadoSolicitado,
        ]);
    }

    /**
     * Contrato al que se asocia la prórroga: uno nuevo (histórico), uno indicado,
     * el que continúa por fechas o, por defecto, el contrato actual.
     *
     * @param  array<string, mixed>  $datos
     */
    private function resolverContratoDestino(
        Colaborador $colaborador,
        array $datos,
        ?ColaboradorContrato $contratoActual,
        CarbonInterface $nuevaFechaRetiro,
        int $usuarioId,
        ContratoVigenciaService $contratoVigencia,
    ): ColaboradorContrato {
        if (! empty($datos['crear_nuevo_contrato'])) {
            return $contratoVigencia->crearContratoHistorico($colaborador, [
                'tipo_contrato' => $datos['nuevo_contrato_tipo'] ?? 'Término Fijo',
                'fecha_inicio' => $datos['nuevo_contrato_inicio'] ?? $datos['fecha_inicio_prorroga'],
                'fecha_fin' => $datos['nuevo_contrato_fin'] ?? $nuevaFechaRetiro,
                'observaciones' => 'Contrato histórico creado al registrar prórroga.',
                'registrado_por' => $usuarioId,
            ]);
        }

        if (! empty($datos['contrato_id'])) {
            $contrato = $colaborador->contratos()->find($datos['contrato_id']);
            if ($contrato) {
                return $contrato;
            }

            throw ValidationException::withMessages([
                'contrato_id' => 'El contrato seleccionado no pertenece al colaborador o ya no está disponible.',
            ]);
        }

        // Detección automática por continuidad de fechas (una sola consulta, sin N+1).
        $inicio = $datos['fecha_inicio_prorroga'] ?? null;

        $porContinuidad = $inicio
            ? $colaborador->contratos()
                ->with(['prorrogas' => fn ($query) => $query->where('tipo', 'prorroga')])
                ->get()
                ->first(fn (ColaboradorContrato $contrato) => $this->fechaFinSecuencia($contrato)?->copy()->addDay()->toDateString() === $inicio)
            : null;

        $contrato = $porContinuidad ?? $contratoActual;
        if (! $contrato) {
            throw ValidationException::withMessages([
                'contrato_id' => 'Debe existir un contrato registrado para asociar esta prórroga.',
            ]);
        }

        return $contrato;
    }

    /**
     * Fecha fin vigente del contrato: la de su última prórroga o, si no tiene, su fecha_fin.
     */
    private function fechaFinSecuencia(?ColaboradorContrato $contrato): ?CarbonInterface
    {
        return $contrato?->loadMissing(['prorrogas' => fn ($query) => $query->where('tipo', 'prorroga')])
            ->prorrogas
            ->sortBy([['fecha_nueva', 'desc'], ['id', 'desc']])
            ->first()?->fecha_nueva
            ?? $contrato?->fecha_fin;
    }

    /* -----------------------------------------------------------------
     |  Utilidades
     | ----------------------------------------------------------------- */

    private function asegurarNoFinalizado(Colaborador $colaborador, string $mensaje = self::MENSAJE_FINALIZADO): void
    {
        abort_if($colaborador->tieneFinalizacionConfirmada(), 403, $mensaje);
    }

    private function autorizarContratosEditados(Colaborador $colaborador, mixed $contratosEditados): void
    {
        if (! is_string($contratosEditados)) {
            return;
        }

        $contratos = json_decode($contratosEditados, true);
        if (! is_array($contratos)) {
            return;
        }

        foreach ($contratos as $contratoEditado) {
            $contratoId = is_array($contratoEditado) ? ($contratoEditado['id'] ?? null) : null;
            if (! $contratoId) {
                continue;
            }

            $contrato = $colaborador->contratos()->findOrFail($contratoId);
            $this->authorize('updateContract', [$colaborador, $contrato]);
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrarCorreccionCargo(
        Colaborador $colaborador,
        ColaboradorCargo $cargo,
        string $accion,
        array $datos = [],
    ): void {
        $usuario = request()->user();
        if (! $usuario?->hasRole(Role::Administrador->value)) {
            return;
        }

        Log::notice('Corrección administrativa del historial de cargos', [
            'usuario_id' => $usuario->id,
            'colaborador_id' => $colaborador->id,
            'cargo_id' => $cargo->id,
            'accion' => $accion,
            'datos' => $datos,
        ]);
    }

    private function asegurarEditable(Colaborador $colaborador): void
    {
        $this->asegurarNoFinalizado($colaborador);

        abort_if(! $colaborador->is_active, 403, 'El colaborador está inactivo y no se puede modificar. Actívelo primero.');
    }

    /**
     * Paso 1 (store y updatePaso1): resuelve los "Otro" y retira los campos de documentos.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepararPaso1(array $data): array
    {
        return Arr::except($this->resolverOtros($data, self::OTROS_PASO1), ColaboradorDocumentoCampos::paso1());
    }

    /**
     * Aplica la foto del request: eliminar_imagen la borra, un archivo nuevo la
     * reemplaza y, sin ninguno de los dos, no se toca la foto guardada.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepararImagen(Request $request, Colaborador $colaborador, array $data): array
    {
        $eliminar = $request->boolean('eliminar_imagen');

        if (! $eliminar && ! $request->hasFile('imagen')) {
            return Arr::except($data, ['imagen']);
        }

        $this->eliminarArchivoPublico($colaborador->imagen);

        return [...$data, 'imagen' => $eliminar ? null : $request->file('imagen')->store('colaboradores', 'private')];
    }

    /**
     * Cuando un campo viene como "Otro", persiste el valor del label.
     *
     * @param  array<string, mixed>  $data  Datos validados del request
     * @param  array<string, array<int, string>>  $mapa  campo => [categoria, campoLabel]
     * @return array<string, mixed>
     */
    private function resolverOtros(array $data, array $mapa): array
    {
        foreach ($mapa as $campo => [$categoria, $campoLabel]) {
            if (($data[$campo] ?? null) !== 'Otro' || empty($data[$campoLabel])) {
                continue;
            }

            $nombre = trim($data[$campoLabel]);

            $campo === 'tipo_documento'
                ? TipoDocumento::firstOrCreate(['nombre' => $nombre], ['es_personalizado' => true])
                : OpcionCatalogo::firstOrCreate(['categoria' => $categoria, 'nombre' => $nombre], ['es_personalizado' => true]);

            $data[$campo] = $nombre;
            $data[$campoLabel] = null;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogos(ColaboradorCatalogoService $catalogos): array
    {
        return [
            'tiposDocumento' => TipoDocumento::orderBy('es_personalizado')->orderBy('nombre')->pluck('nombre')->all(),
            'epsOpciones' => OpcionCatalogo::opcionesDe('eps'),
            'afpOpciones' => OpcionCatalogo::opcionesDe('afp'),
            'arlOpciones' => OpcionCatalogo::opcionesDe('arl'),
            'estadosCiviles' => OpcionCatalogo::opcionesDe('estado_civil'),
            'areasOpciones' => OpcionCatalogo::opcionesDe('area'),
            'tiposContrato' => $catalogos->tiposContrato(),
            'cargos' => $catalogos->cargos(),
            'areasPorCargo' => $catalogos->areasPorCargo(),
            'perfilesCargos' => $catalogos->perfilesCargos(),
            'centros' => OpcionCatalogo::opcionesDe('centro'),
            'centrosTrabajo' => OpcionCatalogo::opcionesDe('centro_trabajo'),
            'centrosOpciones' => OpcionCatalogo::opcionesDe('centro'),
            'centrosTrabajOpciones' => OpcionCatalogo::opcionesDe('centro_trabajo'),
            'motivosRetiro' => config('gente.colaboradores.motivos_retiro'),
            'licenciaCategorias' => config('gente.colaboradores.licencia_conduccion_categorias'),
            'documentoGrupos' => config('gente.documentos_colaborador.grupos'),
            'documentoFields' => config('gente.documentos_colaborador.documentos'),
        ];
    }

    /**
     * Historial cronológico (cargos o contratos) con las fechas como "Y-m-d".
     *
     * @param  array<int, string>  $campos
     * @return array<int, array<string, mixed>>
     */
    private function historial(Relation $relacion, array $campos): array
    {
        return $relacion->reorder()->orderBy('fecha_inicio')->orderBy('id')->get()
            ->map(fn ($registro) => collect($campos)->mapWithKeys(fn (string $campo) => [
                $campo => $registro->{$campo} instanceof CarbonInterface
                    ? $registro->{$campo}->toDateString()
                    : $registro->{$campo},
            ])->all())
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function historialContratos(Colaborador $colaborador): array
    {
        return $colaborador->contratos()
            ->with([
                'prorrogas:id,contrato_id,tipo,documento_path',
                'preavisos:id,contrato_id,documento_path',
                'archivosAsociados:id,contrato_id,path',
            ])
            ->withExists(['prorrogas as tiene_finalizacion' => fn ($query) => $query->where('tipo', 'finalizacion')])
            ->reorder()
            ->orderBy('fecha_inicio')
            ->orderBy('id')
            ->get()
            ->map(fn (ColaboradorContrato $contrato) => [
                'id' => $contrato->id,
                'tipo_contrato' => $contrato->tipo_contrato,
                'tipo_contrato_otro' => $contrato->tipo_contrato_otro,
                'fecha_inicio' => $contrato->fecha_inicio?->toDateString(),
                'fecha_fin' => $contrato->fecha_fin?->toDateString(),
                'estado' => $contrato->tiene_finalizacion ? 'finalizado' : $contrato->estado,
                'cantidad_prorrogas' => $contrato->prorrogas->where('tipo', 'prorroga')->count(),
                'cantidad_archivos' => $contrato->cantidadArchivosAsociados(),
                'puede_editar' => request()->user()?->can('updateContract', [$colaborador, $contrato]) ?? false,
                'puede_eliminar' => request()->user()?->can('deleteContract', [$colaborador, $contrato]) ?? false,
            ])
            ->all();
    }

    private function resolverCargo(Colaborador $colaborador, $cargo): ?ColaboradorCargo
    {
        return $cargo instanceof ColaboradorCargo
            ? $cargo
            : ($colaborador->cargos()->find($cargo) ?? ColaboradorCargo::find($cargo));
    }

    private function sincronizarCargoColaborador(Colaborador $colaborador, ColaboradorCargo $cargo): void
    {
        $colaborador->update([
            'cargo' => $cargo->cargo,
            ...(! empty($cargo->area) ? ['area' => $cargo->area] : []),
        ]);
    }

    /**
     * @param  array<int, string>  $campos
     */
    private function storeDocuments(Request $request, Colaborador $colaborador, array $campos): void
    {
        foreach ($campos as $field) {
            foreach (array_filter(Arr::wrap($request->file($field))) as $file) {
                $colaborador->documentos()->create([
                    'campo' => $field,
                    'path' => $file->store('colaboradores/documentos', 'private'),
                    'fecha_documento' => now()->toDateString(),
                ]);
            }
        }
    }

    /**
     * @param  array<int, string>  $campos
     */
    private function autorizarDocumentosContractuales(
        Request $request,
        Colaborador $colaborador,
        array $campos,
    ): void {
        foreach (array_intersect($campos, ColaboradorDocumentoCampos::contractuales()) as $campo) {
            if ($request->hasFile($campo)) {
                $this->authorize('updateContract', $colaborador);

                return;
            }
        }
    }

    private function registrarCorreccionDocumentoContrato(
        Colaborador $colaborador,
        ?int $documentoId,
        string $accion,
    ): void {
        $usuario = request()->user();
        if (! $usuario?->hasRole(Role::Administrador->value)) {
            return;
        }

        Log::notice('Corrección administrativa de documento contractual', [
            'usuario_id' => $usuario->id,
            'colaborador_id' => $colaborador->id,
            'documento_id' => $documentoId,
            'accion' => $accion,
        ]);
    }

    private function eliminarArchivoPrivado(?string $path): void
    {
        if (! $path) {
            return;
        }

        $disk = Storage::disk('private');

        if ($disk->exists($path) && ! $disk->delete($path)) {
            throw new \RuntimeException('No fue posible eliminar el archivo contractual privado.');
        }
    }

    private function asegurarAccesoArchivoColaborador(Request $request, Colaborador $colaborador): void
    {
        $user = $request->user();
        abort_unless($user, 403);

        if (
            $user->hasRole(Role::Colaborador->value)
            && ! $user->hasAnyRole([
                Role::Administrador->value,
                Role::Gente->value,
                Role::Contratos->value,
            ])
        ) {
            abort_unless((int) $colaborador->user_id === (int) $user->id, 403);
        }
    }

    private function usuariosVinculables(?Colaborador $colaborador = null): Collection
    {
        return User::role(Role::Colaborador->value)
            ->where(fn ($query) => $query
                ->whereDoesntHave('colaborador')
                ->when($colaborador?->user_id, fn ($query) => $query->orWhere('id', $colaborador->user_id)))
            ->orderBy('name')
            ->get(['id', 'name', 'identification_number']);
    }

    /**
     * `toArray()` serializa los casts 'date' como datetime ISO completo, lo que no calza
     * con el "Y-m-d" que esperan los <input type="date"> del wizard. Se normalizan antes
     * de mandarlos a Inertia.
     *
     * @return array<string, mixed>
     */
    private function colaboradorArrayConFechasSimples(Colaborador $colaborador): array
    {
        $data = $colaborador->toArray();

        foreach ($colaborador->getCasts() as $campo => $cast) {
            if ($cast === 'date' && $colaborador->{$campo} !== null) {
                $data[$campo] = $colaborador->{$campo}->toDateString();
            }
        }

        return $data;
    }

    /**
     * @return array<string, array<int, array{path: string, fecha: ?string, deleteUrl: string}>>
     */
    private function documentPaths(Colaborador $colaborador): array
    {
        $paths = [];

        foreach (ColaboradorDocumentoCampos::todas() as $field) {
            $path = $colaborador->{$field};
            // Solo los campos no contractuales se guardan en columnas directas del colaborador.
            // Los contractuales (documento_contrato, etc.) van siempre a colaborador_documentos.
            if ($path && ! in_array($field, ColaboradorDocumentoCampos::contractuales(), true)) {
                $paths[$field] = [[
                    'path' => route('gente.colaboradores.documentos.legacy.download', [
                        'colaborador' => $colaborador,
                        'campo' => $field,
                    ], false),
                    'fecha' => null,
                    'deleteUrl' => route('gente.colaboradores.documentos.legacy.destroy', [
                        'colaborador' => $colaborador,
                        'campo' => $field,
                    ]),
                ]];
            } else {
                $paths[$field] = [];
            }
        }

        foreach ($colaborador->documentos->filter->path as $documento) {
            $esContractual = in_array($documento->campo, ColaboradorDocumentoCampos::contractuales(), true);
            $paths[$documento->campo][] = [
                'path' => route(
                    $esContractual ? 'gente.contratos.archivos.download' : 'gente.colaboradores.documentos.download',
                    $esContractual ? [
                        'colaborador' => $colaborador,
                        'tipo' => 'documento',
                        'registro' => $documento->id,
                    ] : [
                        'colaborador' => $colaborador,
                        'documento' => $documento->id,
                    ],
                    false,
                ),
                'fecha' => $documento->fecha_documento?->format('Y-m-d'),
                ...(! $esContractual || (request()->user()?->can('deleteContract', [$colaborador, $documento->contrato]) ?? false)
                ? ['deleteUrl' => route('gente.colaboradores.documentos.destroy', [
                    'colaborador' => $colaborador,
                    'documento' => $documento->id,
                ])]
                : []),
            ];
        }

        return $paths;
    }
}