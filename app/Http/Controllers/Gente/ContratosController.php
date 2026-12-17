<?php

namespace App\Http\Controllers\Gente;

use App\Exports\Gente\ContratosExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Gente\UpdateContratoColaboradorRequest;
use App\Http\Requests\Gente\UpdateContratoProrrogaRequest;
use App\Enums\Role;
use App\Models\Gente\ColaboradorContrato;
use App\Models\Gente\Preaviso;
use App\Models\Gente\ContratoProrroga;
use App\Models\Gente\OpcionCatalogo;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorActivacionHistorial;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Services\Gente\ContratoVigenciaService;
use App\Services\Seguridad\ColaboradorCatalogoService;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContratosController extends Controller
{
    private const TIMEZONE_CERTIFICADO = 'America/Bogota';

    public const CAMPOS_CONTRATO = [
        'documento_contrato' => 'Contrato firmado',
    ];

    private const CAMPO_PREAVISO = 'documento_preaviso_terminacion';

    private const REGLAS_ARCHIVO = [
        'file',
        'mimes:'.ColaboradorDocumentoCampos::MIMES,
        'max:10240',
    ];

    private const MENSAJES_ARCHIVO = [
        'documento.max' => 'El documento no puede superar los 10 MB.',
        'documento_contrato.*.max' => 'El documento no puede superar los 10 MB.',
    ];

    /* ───────────────────────────── Listado ───────────────────────────── */

    public function index(Request $request, ContratoVigenciaService $contratoVigencia): Response
    {
        $this->authorize('viewAnyContracts', Colaborador::class);

        $filters = $this->filtros($request);
        $colaboradores = $this->consultaContratos($filters)->paginate(15)->withQueryString();

        $colaboradores->getCollection()->transform(function (Colaborador $colaborador) use ($contratoVigencia): Colaborador {
            $tieneFinalizacion = (bool) $colaborador->tiene_finalizacion;
            $vigencia = $contratoVigencia->calcularEstadoVigencia(
                $colaborador->ultima_fecha_prorroga ?? $colaborador->fecha_retiro_empresa,
                $tieneFinalizacion,
                // Inactivo sin finalización formal: no mostrar como vencido.
                ! $colaborador->is_active && ! $tieneFinalizacion,
            );

            $colaborador->setAttribute('estado_contrato', $vigencia['estado']);
            $colaborador->setAttribute('dias_para_vencimiento', $vigencia['dias_para_vencimiento']);

            return $colaborador;
        });

        return Inertia::render('gente/contratos/index', compact('colaboradores', 'filters'));
    }

    public function exportar(Request $request)
    {
        $this->authorize('viewAnyContracts', Colaborador::class);

        $colaboradores = $this->consultaContratos($this->filtros($request))
            ->with([
                'prorrogas' => fn (HasMany $query) => $query
                    ->where('tipo', 'prorroga')
                    ->reorder()
                    ->orderBy('fecha_nueva')
                    ->orderBy('id'),
                'documentos' => fn (HasMany $query) => $query
                    ->select('id', 'colaborador_id', 'campo', 'path', 'fecha_documento')
                    ->where('campo', self::CAMPO_PREAVISO),
            ])
            ->get();

        return Excel::download(new ContratosExport($colaboradores), 'contratos.xlsx');
    }

    private function filtros(Request $request): array
    {
        return collect([
            'search',
            'estado',
            'estado_contrato',
            'fecha_inicio_desde',
            'fecha_inicio_hasta',
            'fecha_fin_desde',
            'fecha_fin_hasta',
        ])->mapWithKeys(fn (string $campo) => [
            $campo => $request->string($campo, $campo === 'estado' ? 'todos' : '')->trim()->toString(),
        ])->all();
    }

    private function consultaContratos(array $filtros): Builder
    {
        [
            'search' => $search,
            'estado' => $estado,
            'estado_contrato' => $estadoContrato,
            'fecha_inicio_desde' => $fechaInicioDesde,
            'fecha_inicio_hasta' => $fechaInicioHasta,
            'fecha_fin_desde' => $fechaFinDesde,
            'fecha_fin_hasta' => $fechaFinHasta,
        ] = $filtros;

        $diasAlerta = (int) config('gente.dias_alerta_vencimiento_contrato', 35);
        $hoy = Carbon::today()->toDateString();
        $limite = Carbon::today()->addDays($diasAlerta)->toDateString();

        [$condicion, $valores] = match ($estadoContrato) {
            'vigente' => ['> ?', [$limite]],
            'por_vencer' => ['BETWEEN ? AND ?', [$hoy, $limite]],
            'vencido' => ['< ?', [$hoy]],
            default => [null, []],
        };

        $esFinalizacion = fn ($query) => $query->where('tipo', 'finalizacion');
        $esProrroga = fn (Builder $query) => $query->where('tipo', 'prorroga');

        return Colaborador::query()
            ->select([
                'id', 'cedula', 'nombres', 'apellidos', 'cargo', 'tipo_contrato',
                'fecha_ingreso_empresa', 'fecha_retiro_empresa', 'is_active',
            ])
            ->withExists(['prorrogas as tiene_finalizacion' => fn ($query) => $query
                ->where('tipo', 'finalizacion')
                ->where((new Colaborador)->qualifyColumn('is_active'), false)])
            ->withCount(['prorrogas as cantidad_prorrogas' => $esProrroga])
            ->withMax(['prorrogas as ultima_fecha_prorroga' => $esProrroga], 'fecha_nueva')
            ->completos()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('nombres', 'like', "%{$search}%")
                ->orWhere('apellidos', 'like', "%{$search}%")
                ->orWhere('cedula', 'like', "%{$search}%")
                ->orWhereRaw("CONCAT(nombres, ' ', apellidos) LIKE ?", ["%{$search}%"])
                ->orWhereRaw("CONCAT(apellidos, ' ', nombres) LIKE ?", ["%{$search}%"])))
            ->when(in_array($estado, ['activo', 'inactivo'], true), fn ($q) => $q->where('is_active', $estado === 'activo'))
            // Estado del contrato
            ->when($condicion, fn ($q) => $q
                ->whereDoesntHave('prorrogas', $esFinalizacion)
                ->whereNotNull('fecha_retiro_empresa')
                ->whereRaw($this->sqlFechaVigente()." {$condicion}", $valores))
            ->when($estadoContrato === 'finalizado', fn ($q) => $q->whereHas('prorrogas', $esFinalizacion))
            ->when($estadoContrato === 'sin_fecha', fn ($q) => $q->whereNull('fecha_retiro_empresa'))
            // Rangos de fechas
            ->when($fechaInicioDesde !== '', fn ($q) => $q->whereDate('fecha_ingreso_empresa', '>=', $fechaInicioDesde))
            ->when($fechaInicioHasta !== '', fn ($q) => $q->whereDate('fecha_ingreso_empresa', '<=', $fechaInicioHasta))
            ->when($fechaFinDesde !== '', fn ($q) => $q->whereRaw($this->sqlFechaVigente().' >= ?', [$fechaFinDesde]))
            ->when($fechaFinHasta !== '', fn ($q) => $q->whereRaw($this->sqlFechaVigente().' <= ?', [$fechaFinHasta]))
            ->orderBy('nombres');
    }

    /**
     * Fecha de vencimiento vigente real: la fecha_nueva de la última prórroga
     * si existe, o fecha_retiro_empresa.
     */
    private function sqlFechaVigente(): string
    {
        return 'COALESCE(
            (SELECT MAX(cp.fecha_nueva) FROM contrato_prorrogas cp
             WHERE cp.colaborador_id = colaboradores.id
               AND cp.tipo = "prorroga"),
            colaboradores.fecha_retiro_empresa
        )';
    }

    /* ───────────────────────────── Detalle ───────────────────────────── */

    public function show(
        Colaborador $colaborador,
        ColaboradorCatalogoService $catalogos,
        ContratoVigenciaService $contratoVigencia,
    ): Response {
        $this->authorize('viewContract', $colaborador);

        $documentosMap = $this->documentosContrato($colaborador);
        $historialActivaciones = $this->historialActivaciones($colaborador);

        $contratoActual = $contratoVigencia->contratoActual($colaborador);
        $ultimaProrrogaContratoActual = $this->ultimaProrroga($contratoActual?->prorrogas());
        $fechaVigenteActual = $ultimaProrrogaContratoActual?->fecha_nueva
            ?? $contratoActual?->fecha_fin
            ?? $colaborador->fecha_retiro_empresa
            ?? $colaborador->contrato_fecha_hasta;

        $tieneFinalizacion = $colaborador->tieneFinalizacionConfirmada();
        $estadoVigenciaActual = $contratoVigencia->calcularEstadoVigencia(
            $fechaVigenteActual,
            $tieneFinalizacion,
            // Inactivo sin finalización formal: no mostrar como vencido.
            ! $colaborador->is_active && ! $tieneFinalizacion,
        );

        $fechasFinalizacion = $this->fechasFinalizacion(
            $colaborador,
            $fechaVigenteActual,
            $this->inicioProrroga($ultimaProrrogaContratoActual)
                ?? $contratoActual?->fecha_inicio
                ?? $colaborador->fecha_ingreso_empresa
                ?? $colaborador->contrato_fecha_desde,
            $tieneFinalizacion,
        );
        [$fechasFinalizacionList, $otrosPreavisos] = $this->preavisos($colaborador, $fechasFinalizacion);

        $prorrogasCronologicas = $colaborador->prorrogas()
            ->where('tipo', 'prorroga')
            ->reorder()
            ->orderBy('fecha_nueva')
            ->orderBy('id')
            ->get();
        $colaborador->setRelation('prorrogas', $prorrogasCronologicas);
        $numeroProrrogaPorId = $contratoVigencia->numerarProrrogas($prorrogasCronologicas);

        return Inertia::render('gente/contratos/show', [
            'colaborador' => [
                ...$colaborador->only([
                    'id', 'cedula', 'nombres', 'apellidos', 'cargo', 'area', 'tipo_contrato', 'imagen',
                    // Antecedentes y reingreso
                    'ha_trabajado_antes', 'cargo_anterior', 'motivo_retiro', 'motivo_retiro_observaciones',
                    // Ubicación
                    'centro', 'centro_trabajo',
                ]),
                'nombre_completo' => "{$colaborador->nombres} {$colaborador->apellidos}",
                'tipo_contrato' => $contratoActual?->tipo_contrato ?? $colaborador->tipo_contrato,
                'fecha_ingreso_empresa' => $this->formatFecha($contratoActual?->fecha_inicio ?? $colaborador->fecha_ingreso_empresa),
                'fecha_retiro_empresa' => $this->formatFecha($fechaVigenteActual),
                'fecha_ultima_laboral' => $this->formatFecha($colaborador->fecha_ultima_laboral),
                'contrato_fecha_desde' => $this->formatFecha($colaborador->contrato_fecha_desde),
                'contrato_fecha_hasta' => $this->formatFecha($colaborador->contrato_fecha_hasta),
                'fecha_vencimiento_vigente' => $this->formatFecha($fechaVigenteActual),
                'estado_contrato' => $estadoVigenciaActual['estado'],
                'dias_para_vencimiento' => $estadoVigenciaActual['dias_para_vencimiento'],
                'tiene_finalizacion' => $tieneFinalizacion,
                'contrato_actual_id' => $contratoActual?->id,
                'cantidad_prorrogas_contrato_actual' => $contratoVigencia->cantidadProrrogas($colaborador, $contratoActual),
                'cantidad_archivos_contrato_actual' => $contratoActual?->cantidadArchivosAsociados() ?? 0,
                'contrato_actual_es_aprendiz' => $contratoActual
                    ? $contratoActual->esAprendiz()
                    : $contratoVigencia->esAprendiz($colaborador, $contratoActual),
                'is_active' => (bool) $colaborador->is_active,
                'historial_activaciones' => $historialActivaciones,
                'prorrogas' => $this->historialProrrogas($colaborador, $numeroProrrogaPorId),
                'historial_cargos' => $this->historialCargos($colaborador, $numeroProrrogaPorId),
                'historial_contratos' => $this->historialContratos($colaborador),
            ],
            'documentos' => $documentosMap,
            'catalogos' => [
                'cargos' => $catalogos->cargos(),
                'areasOpciones' => OpcionCatalogo::opcionesDe('area'),
                'tiposContrato' => $catalogos->tiposContrato(),
                'perfilesCargos' => $catalogos->perfilesCargos(),
            ],
            'fechas_preaviso' => $fechasFinalizacionList,
            'otros_preavisos' => $otrosPreavisos,
            'campos' => collect(self::CAMPOS_CONTRATO)->map(fn ($label, $key) => compact('key', 'label'))->values(),
        ]);
    }

    public function descargarArchivo(
        Colaborador $colaborador,
        string $tipo,
        string $registro,
    ): StreamedResponse {
        $this->authorize('viewContract', $colaborador);

        [$path, $nombre] = match ($tipo) {
            'documento' => $this->archivoDocumento($colaborador, $registro),
            'prorroga' => $this->archivoProrroga($colaborador, $registro),
            'preaviso' => $this->archivoPreaviso($colaborador, $registro),
            default => abort(404),
        };

        abort_unless(Storage::disk('private')->exists($path), 404);

        return Storage::disk('private')->response($path, $nombre);
    }

    private function documentosContrato(Colaborador $colaborador): array
    {
        $documentosMap = collect(self::CAMPOS_CONTRATO)
            ->map(fn () => [])
            ->all();

        // Documentos en la tabla colaborador_documentos
        $docsDB = $colaborador->documentos()
            ->whereIn('campo', array_keys(self::CAMPOS_CONTRATO))
            ->orderBy('id')
            ->get();

        foreach ($docsDB as $doc) {
            $documentosMap[$doc->campo][] = [
                'id' => $doc->id,
                'contrato_id' => $doc->contrato_id,
                'path' => $this->urlDescargaArchivo($colaborador, 'documento', $doc->id),
                'fecha' => $doc->fecha_documento?->format('Y-m-d'),
                'name' => $doc->nombre_original ?? $this->nombreArchivo($doc->path),
                'tipo_contrato' => $doc->tipo_contrato,
                'puede_editar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
                'puede_eliminar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
            ];
        }

        return $documentosMap;
    }

    private function historialActivaciones(Colaborador $colaborador): array
    {
        try {
            return $colaborador->activacionHistorial()
                ->with('user:id,name')
                ->orderByDesc('fecha')
                ->get()
                ->map(fn ($h) => [
                    'id' => (string) $h->id,
                    'is_active' => (bool) $h->is_active,
                    'tipo' => $h->tipo,
                    'fecha' => $h->fecha?->format('d/m/Y h:i A'),
                    'motivo' => $h->motivo,
                    'observaciones' => $h->observaciones,
                    'usuario' => $h->user?->name,
                ])
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function historialProrrogas(Colaborador $colaborador, Collection $numeroProrrogaPorId): array
    {
        return $colaborador->prorrogas()
            ->with(['registradoPor:id,name', 'contrato'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'fecha_anterior' => $p->fecha_anterior?->format('Y-m-d'),
                'fecha_inicio' => $p->fechaInicioEfectiva()?->format('Y-m-d'),
                'fecha_nueva' => $p->fecha_nueva?->format('Y-m-d'),
                'contrato_id' => $p->contrato_id,
                'numero_prorroga' => $p->tipo === 'prorroga' ? $numeroProrrogaPorId->get($p->id) : null,
                'tipo' => $p->tipo,
                'observaciones' => $p->observaciones,
                'documento_path' => $p->documento_path
                    ? $this->urlDescargaArchivo($colaborador, 'prorroga', $p->id)
                    : null,
                'documento_nombre' => $p->documento_nombre ?? $this->nombreArchivo($p->documento_path),
                'registrado_por' => $p->registradoPor?->name,
                'fecha_registro' => $p->created_at->format('d/m/Y H:i'),
                'puede_editar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
                'puede_eliminar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
            ])
            ->values()
            ->all();
    }

    /** Cada cargo se asocia al periodo contractual al que pertenece su fecha de inicio. */
    private function historialCargos(Colaborador $colaborador, Collection $numeroProrrogaPorId)
    {
        return $colaborador->cargos()
            ->orderByDesc('fecha_inicio')
            ->get()
            ->map(function ($c) use ($colaborador, $numeroProrrogaPorId) {
                $periodo = $c->fecha_inicio ? $colaborador->periodoCargoParaFecha($c->fecha_inicio) : null;

                return [
                    ...$c->only(['id', 'cargo', 'area', 'perfil_nombre', 'perfil', 'estado']),
                    'fecha_inicio' => $this->formatFecha($c->fecha_inicio),
                    'fecha_fin' => $this->formatFecha($c->fecha_fin),
                    'pertenece_a' => match (true) {
                        $periodo === null => 'Sin periodo contractual asociado',
                        $periodo['tipo'] === 'prorroga' && $periodo['prorroga'] !== null => 'Prórroga '
                            .$numeroProrrogaPorId->get($periodo['prorroga']->id),
                        default => 'Contrato inicial',
                    },
                    'puede_editar' => request()->user()?->can('updateContractCargo', [$colaborador, $c]) ?? false,
                    'puede_eliminar' => request()->user()?->can('deleteContractCargo', [$colaborador, $c]) ?? false,
                ];
            })
            ->values();
    }

    /** Contratos en orden cronológico, con fechas vacías al final. */
    private function historialContratos(Colaborador $colaborador): array
    {
        $contratos = $colaborador->contratos()
            ->reorder()
            ->orderByRaw('CASE WHEN fecha_inicio IS NULL THEN 1 ELSE 0 END')
            ->orderBy('fecha_inicio')
            ->orderBy('id')
            ->withCount(['prorrogas as cantidad_prorrogas' => fn ($q) => $q->where('tipo', 'prorroga')])
            ->withExists(['prorrogas as tiene_finalizacion' => fn ($q) => $q->where('tipo', 'finalizacion')])
            ->with(['prorrogas' => fn ($q) => $q->orderByDesc('fecha_nueva')->orderByDesc('id')])
            ->with(['preavisos:id,contrato_id,documento_path', 'archivosAsociados:id,contrato_id,path'])
            ->with('registradoPor:id,name')
            ->get();

        if ($contratos->isEmpty()) {
            $fechaInicio = $colaborador->fecha_ingreso_empresa ?? $colaborador->contrato_fecha_desde;
            if (! $fechaInicio) {
                return [];
            }

            $fechaFin = $colaborador->fecha_retiro_empresa ?? $colaborador->contrato_fecha_hasta;

            return [[
                'id' => 0,
                'tipo_contrato' => $colaborador->tipo_contrato,
                'tipo_contrato_otro' => $colaborador->tipo_contrato_otro,
                'cargo' => $colaborador->cargo,
                'area' => $colaborador->area,
                'cantidad_prorrogas' => 0,
                'observaciones' => null,
                'fecha_inicio' => $this->formatFecha($fechaInicio),
                'fecha_fin' => $this->formatFecha($fechaFin),
                'fecha_vigencia' => $this->formatFecha($fechaFin),
                'ultima_prorroga_fecha' => null,
                'es_aprendiz' => false,
                'estado' => $colaborador->is_active ? 'activo' : 'finalizado',
                'registrado_por' => null,
                'fecha_registro' => null,
                'puede_editar' => false,
                'puede_eliminar' => false,
                'es_legacy' => true,
            ]];
        }

        return $contratos
            ->map(function ($c) use ($colaborador) {
                $ultimaProrrogaContrato = $c->prorrogas->firstWhere('tipo', 'prorroga');

                return [
                    ...$c->only(['id', 'tipo_contrato', 'tipo_contrato_otro', 'cargo', 'area', 'cantidad_prorrogas', 'observaciones']),
                    'cantidad_archivos' => $c->cantidadArchivosAsociados(),
                    'fecha_inicio' => $this->formatFecha($c->fecha_inicio),
                    'fecha_fin' => $this->formatFecha($c->fecha_fin),
                    'fecha_vigencia' => $this->formatFecha($ultimaProrrogaContrato?->fecha_nueva ?? $c->fecha_fin),
                    'ultima_prorroga_fecha' => $this->formatFecha($ultimaProrrogaContrato?->fecha_nueva),
                    'es_aprendiz' => $c->esAprendiz(),
                    'estado' => $c->tiene_finalizacion ? 'finalizado' : $c->estado,
                    'registrado_por' => $c->registradoPor?->name,
                    'fecha_registro' => $c->created_at->format('d/m/Y H:i'),
                    'puede_editar' => request()->user()?->can('updateContract', [$colaborador, $c]) ?? false,
                    'puede_eliminar' => request()->user()?->can('deleteContractHistory', [$colaborador, $c]) ?? false,
                    // Subir o reemplazar el PDF no requiere que el contrato esté activo.
                    'puede_subir_documento' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
                ];
            })
            ->values()
            ->all();
    }

    /* ─────────────────────── Fechas y preavisos ─────────────────────── */

    /** Fechas de finalización detectadas, indexadas por Y-m-d. La primera registrada gana. */
    private function fechasFinalizacion(
        Colaborador $colaborador,
        $fechaVigenteActual,
        $fechaDesdeActual,
        bool $tieneFinalizacion,
    ): Collection {
        $fechasFinalizacion = collect();

        // 1. Vencimiento del contrato vigente
        $this->agregarFecha(
            $fechasFinalizacion,
            $fechaVigenteActual,
            $fechaDesdeActual,
            $tieneFinalizacion ? 'Finalización confirmada' : 'Fecha actual de vencimiento',
            true,
        );

        // 2. Prórrogas
        foreach ($colaborador->prorrogas()->orderBy('created_at')->get() as $p) {
            $this->agregarFecha(
                $fechasFinalizacion,
                $p->fecha_nueva,
                $this->inicioProrroga($p),
                $p->tipo === 'finalizacion' ? 'Finalización' : 'Histórico',
            );
        }

        // 3. Contratos iniciales: por contrato, primera prórroga global y datos del colaborador
        $iniciales = $colaborador->contratos()->orderBy('fecha_inicio')->get()
            ->map(fn ($c) => [
                $this->primeraProrroga($c->prorrogas())?->fecha_anterior ?? $c->fecha_fin,
                $c->fecha_inicio ?? $colaborador->fecha_ingreso_empresa,
            ])
            ->toBase()
            ->push([
                $this->primeraProrroga($colaborador->prorrogas())?->fecha_anterior,
                $colaborador->fecha_ingreso_empresa,
            ])
            ->push([
                $colaborador->contrato_fecha_hasta,
                $colaborador->contrato_fecha_desde ?? $colaborador->fecha_ingreso_empresa,
            ]);

        foreach ($iniciales as [$fechaFin, $fechaInicio]) {
            $this->agregarFecha($fechasFinalizacion, $fechaFin, $fechaInicio, 'Contrato inicial');
        }

        $puedeEditar = request()->user()?->can('updateContract', $colaborador) ?? false;

        return $fechasFinalizacion->map(fn (array $fecha) => [
            ...$fecha,
            'puede_editar' => $puedeEditar,
        ]);
    }

    private function agregarFecha(
        Collection $fechasFinalizacion,
        $fechaFin,
        $fechaInicio,
        string $estado,
        bool $esActual = false,
    ): void {
        if (! $fechaFin) {
            return;
        }

        try {
            $fecha = Carbon::parse($fechaFin);
            $clave = $fecha->format('Y-m-d');

            if ($fechasFinalizacion->has($clave)) {
                return;
            }

            $fechasFinalizacion->put($clave, [
                'fecha' => $clave,
                'fecha_formateada' => $fecha->format('d/m/Y'),
                'es_actual' => $esActual,
                'estado' => $estado,
                'fecha_desde' => $fechaInicio ? Carbon::parse($fechaInicio)->format('d/m/Y') : null,
                'fecha_hasta' => $fecha->format('d/m/Y'),
            ]);
        } catch (\Throwable) {
            // Ignorar fecha inválida
        }
    }

    /** @return array{0: Collection, 1: array} [fechas con su documento, preavisos sin fecha conocida] */
    private function preavisos(Colaborador $colaborador, Collection $fechasFinalizacion): array
    {
        $preavisosDocs = $colaborador->documentos()
            ->where('campo', self::CAMPO_PREAVISO)
            ->orderByDesc('id')
            ->get();

        $datos = fn ($doc) => [
            'id' => $doc->id,
            'name' => basename($doc->path),
            'path' => $this->urlDescargaArchivo($colaborador, 'documento', $doc->id),
            'fecha' => $doc->fecha_documento?->format('Y-m-d'),
            'puede_editar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
            'puede_eliminar' => request()->user()?->can('manageContractFiles', $colaborador) ?? false,
        ];

        $lista = $fechasFinalizacion->values()->map(function (array $item) use ($preavisosDocs, $datos) {
            $doc = $preavisosDocs->first(fn ($d) => $d->fecha_documento?->format('Y-m-d') === $item['fecha']);

            return [...$item, 'documento' => $doc ? $datos($doc) : null];
        });

        $otros = $preavisosDocs
            ->reject(fn ($d) => $d->fecha_documento && $fechasFinalizacion->has($d->fecha_documento->format('Y-m-d')))
            ->map($datos)
            ->values()
            ->all();

        return [$lista, $otros];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function archivoDocumento(Colaborador $colaborador, string $registro): array
    {
        $documento = $colaborador->documentos()->findOrFail($registro);
        $this->asegurarPertenece($colaborador, $documento);

        return [$this->rutaPrivada($documento->path), $documento->nombre_original ?: basename($documento->path)];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function archivoProrroga(Colaborador $colaborador, string $registro): array
    {
        $prorroga = $colaborador->prorrogas()->findOrFail($registro);
        $this->asegurarPertenece($colaborador, $prorroga);

        return [
            $this->rutaPrivada($prorroga->documento_path),
            $prorroga->documento_nombre ?: basename($prorroga->documento_path),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function archivoPreaviso(Colaborador $colaborador, string $registro): array
    {
        $preaviso = $colaborador->preavisos()->findOrFail($registro);
        $this->asegurarPertenece($colaborador, $preaviso);

        return [
            $this->rutaPrivada($preaviso->documento_path),
            $preaviso->documento_nombre ?: basename($preaviso->documento_path),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function rutaPrivada(?string $path): string
    {
        abort_unless(
            $path && str_starts_with($path, 'colaboradores/') && ! str_contains($path, '..') && ! str_contains($path, '\\'),
            404,
        );

        return $path;
    }

    private function urlDescargaArchivo(Colaborador $colaborador, string $tipo, string|int $registro): string
    {
        return route('gente.contratos.archivos.download', [
            'colaborador' => $colaborador,
            'tipo' => $tipo,
            'registro' => $registro,
        ]);
    }

    /* ──────────────────────────── Documentos ─────────────────────────── */

    public function storeDocumentos(Request $request, Colaborador $colaborador): RedirectResponse
    {
        if (! $request->hasFile('documento_contrato')) {
            return back()->withErrors([
                'documentos' => 'No se recibió ningún archivo. Intenta adjuntarlo nuevamente.',
            ]);
        }

        $camposPermitidos = array_keys(self::CAMPOS_CONTRATO);
        $rules = [
            'contrato_id' => [
                'required',
                'integer',
                Rule::exists('colaborador_contratos', 'id')->where('colaborador_id', $colaborador->id),
            ],
        ];

        foreach ($camposPermitidos as $campo) {
            $rules[$campo] = ['nullable', 'array'];
            $rules["{$campo}.*"] = self::REGLAS_ARCHIVO;
        }

        $validated = $request->validate($rules, self::MENSAJES_ARCHIVO);
        $contrato = $colaborador->contratos()->findOrFail($validated['contrato_id']);
        $this->authorize('updateContract', [$colaborador, $contrato]);
        $this->registrarCorreccionHistorial($colaborador, $contrato, 'actualizar_documento');

        foreach ($camposPermitidos as $campo) {
            foreach (array_filter(Arr::wrap($request->file($campo))) as $archivo) {
                if (! $path = $archivo->store('colaboradores/documentos', 'private')) {
                    return back()->withErrors([
                        'documentos' => 'No fue posible guardar el archivo. Intenta nuevamente.',
                    ]);
                }

                $documento = $contrato->documentos()->first();
                $pathAnterior = $documento?->path;
                $atributos = [
                    'colaborador_id' => $colaborador->id,
                    'contrato_id' => $contrato->id,
                    'campo' => $campo,
                    'path' => $path,
                    'nombre_original' => $archivo->getClientOriginalName(),
                    'tipo_contrato' => $contrato->tipo_contrato,
                    'fecha_documento' => $contrato->fecha_inicio,
                ];

                DB::transaction(fn () => $documento
                    ? $documento->update($atributos)
                    : $colaborador->documentos()->create($atributos));

                if ($pathAnterior !== $path) {
                    $this->eliminarArchivo($pathAnterior);
                }
            }
        }

        return back()->with('status', 'Documentación actualizada correctamente.');
    }

    public function destroyDocumento(Colaborador $colaborador, string|int $documento): RedirectResponse
    {
        if (! $doc = ColaboradorDocumento::find($documento)) {
            return back()->with('status', 'El documento ya ha sido eliminado.');
        }

        $this->asegurarPertenece($colaborador, $doc);
        $this->authorize('deleteContract', [$colaborador, $doc->contrato]);
        $this->registrarCorreccionHistorial($colaborador, $doc->contrato, 'eliminar_documento', ['documento_id' => $doc->id]);
        $doc->delete();

        return back()->with('status', 'Documento eliminado correctamente.');
    }

    /** Elimina solo el archivo físico y limpia el path; el registro se conserva. */
    public function clearArchivoDocumento(Colaborador $colaborador, string|int $documento): RedirectResponse
    {
        if (! $doc = ColaboradorDocumento::find($documento)) {
            return back()->with('status', 'El documento ya no existe.');
        }

        $this->asegurarPertenece($colaborador, $doc);
        $this->authorize('deleteContract', [$colaborador, $doc->contrato]);
        $this->registrarCorreccionHistorial($colaborador, $doc->contrato, 'quitar_archivo_documento', ['documento_id' => $doc->id]);
        abort_if(! array_key_exists($doc->campo, self::CAMPOS_CONTRATO), 403);

        $path = $doc->path;
        DB::transaction(fn () => $doc->update(['path' => null, 'nombre_original' => null]));
        $this->eliminarArchivo($path);

        return back()->with('status', 'Archivo quitado correctamente.');
    }

    public function storePreaviso(Request $request, Colaborador $colaborador): RedirectResponse
    {
        $this->authorize('updateContract', $colaborador);

        $request->validate([
            'documento' => ['required', ...self::REGLAS_ARCHIVO],
            'fecha' => ['required', 'date'],
        ], self::MENSAJES_ARCHIVO);

        $fechaStr = Carbon::parse($request->input('fecha'))->format('Y-m-d');
        $path = $request->file('documento')->store('colaboradores/documentos', 'private');
        if (! $path) {
            return back()->withErrors(['documento' => 'No fue posible guardar el archivo. Intenta nuevamente.']);
        }

        $atributos = ['campo' => self::CAMPO_PREAVISO, 'fecha_documento' => $fechaStr];

        $existente = $colaborador->documentos()->where($atributos)->first();
        $pathAnterior = $existente?->path;
        DB::transaction(fn () => $existente
            ? $existente->update(['path' => $path])
            : $colaborador->documentos()->create([...$atributos, 'path' => $path]));
        $this->eliminarArchivo($pathAnterior);

        return back()->with('status', 'Preaviso guardado correctamente.');
    }

    public function storeDocumentoProrroga(Request $request, Colaborador $colaborador, ContratoProrroga $prorroga): RedirectResponse
    {
        $this->asegurarPertenece($colaborador, $prorroga);
        $this->authorize('updateContract', [$colaborador, $prorroga->contrato]);
        $this->registrarCorreccionHistorial($colaborador, $prorroga->contrato, 'actualizar_documento_prorroga', ['prorroga_id' => $prorroga->id]);

        $request->validate(['documento' => ['required', ...self::REGLAS_ARCHIVO]], self::MENSAJES_ARCHIVO);
        $archivo = $request->file('documento');

        $pathAnterior = $prorroga->documento_path;
        $path = $archivo->store('colaboradores/prorrogas', 'private');
        if (! $path) {
            return back()->withErrors(['documento' => 'No fue posible guardar el archivo. Intenta nuevamente.']);
        }

        DB::transaction(fn () => $prorroga->update([
            'documento_path' => $path,
            'documento_nombre' => $archivo->getClientOriginalName(),
        ]));
        $this->eliminarArchivo($pathAnterior);

        return back()->with('status', 'Documento de prórroga subido correctamente.');
    }

    public function destroyDocumentoProrroga(Colaborador $colaborador, ContratoProrroga $prorroga): RedirectResponse
    {
        $this->asegurarPertenece($colaborador, $prorroga);
        $this->authorize('deleteContract', [$colaborador, $prorroga->contrato]);
        $this->registrarCorreccionHistorial($colaborador, $prorroga->contrato, 'eliminar_documento_prorroga', ['prorroga_id' => $prorroga->id]);

        $path = $prorroga->documento_path;
        DB::transaction(fn () => $prorroga->update(['documento_path' => null, 'documento_nombre' => null]));
        $this->eliminarArchivo($path);

        return back()->with('status', 'Documento de prórroga eliminado correctamente.');
    }

    /* ─────────────────── Prórrogas, contratos e historial ────────────── */

    public function updateProrroga(
        UpdateContratoProrrogaRequest $request,
        Colaborador $colaborador,
        ContratoProrroga $prorroga,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $datos = $request->validated();
        $datos['fecha_inicio'] = $datos['tipo'] === 'prorroga' ? ($datos['fecha_inicio'] ?? null) : null;
        $this->registrarCorreccionHistorial($colaborador, $prorroga->contrato, 'actualizar_prorroga', [
            'prorroga_id' => $prorroga->id,
            'datos' => $datos,
        ]);

        $contratoVigencia->actualizarProrroga($colaborador, $prorroga, $datos);

        return back()->with('status', 'Historial de contrato actualizado correctamente.');
    }

    public function destroyProrroga(
        Colaborador $colaborador,
        ContratoProrroga $prorroga,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse
    {
        $this->asegurarPertenece($colaborador, $prorroga);
        $this->authorize('deleteContract', [$colaborador, $prorroga->contrato]);

        $this->registrarCorreccionHistorial($colaborador, $prorroga->contrato, 'eliminar_prorroga', ['prorroga_id' => $prorroga->id]);
        $contratoVigencia->eliminarProrroga($colaborador, $prorroga);

        return back()->with('status', 'Registro de prórroga eliminado correctamente.');
    }

    public function updateDatosContrato(
        UpdateContratoColaboradorRequest $request,
        Colaborador $colaborador,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $this->authorize('updateContract', $colaborador);
        $datos = $request->validated();
        $atributos = Arr::only($datos, ['cargo', 'tipo_contrato']);
        foreach ([
            'fecha_ingreso_empresa' => 'fecha_inicio',
            'fecha_retiro_empresa' => 'fecha_fin',
        ] as $origen => $destino) {
            if (array_key_exists($origen, $datos)) {
                $atributos[$destino] = $datos[$origen];
            }
        }

        $contratoVigencia->guardarContratoActual($colaborador, $atributos);
        if (array_key_exists('cargo', $datos)) {
            $colaborador->update(['cargo' => $datos['cargo']]);
        }

        return back()->with('status', 'Datos del contrato actualizados correctamente.');
    }

    public function destroyDatosContrato(Colaborador $colaborador, ContratoVigenciaService $contratoVigencia): RedirectResponse
    {
        $this->authorize('deleteContract', $colaborador);
        if ($contrato = $contratoVigencia->contratoActual($colaborador)) {
            $contratoVigencia->eliminarContrato($colaborador, $contrato);
        } else {
            $contratoVigencia->sincronizarColaborador($colaborador);
        }

        return back()->with('status', 'Datos actuales del contrato eliminados correctamente.');
    }

    public function destroyAntecedente(Colaborador $colaborador): RedirectResponse
    {
        $this->asegurarEditable($colaborador);

        $colaborador->update([
            'ha_trabajado_antes' => 'no',
            'cargo_anterior' => null,
            'fecha_ultima_laboral' => null,
        ]);

        return back()->with('status', 'El antecedente laboral anterior fue eliminado correctamente.');
    }

    public function updateActivacion(
        Request $request,
        Colaborador $colaborador,
        ColaboradorActivacionHistorial $activacion,
    ): RedirectResponse {
        $this->asegurarPertenece($colaborador, $activacion);

        $activacion->update($request->validate([
            'motivo' => ['nullable', 'string', 'max:255'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]));

        return back()->with('status', 'Registro de activación actualizado correctamente.');
    }

    public function destroyActivacion(
        Colaborador $colaborador,
        ColaboradorActivacionHistorial $activacion,
    ): RedirectResponse {
        $this->asegurarPertenece($colaborador, $activacion);
        $activacion->delete();

        return back()->with('status', 'Registro de activación eliminado correctamente.');
    }

    public function updateContratoHistorial(
        Request $request,
        Colaborador $colaborador,
        ColaboradorContrato $contrato,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $this->asegurarPertenece($colaborador, $contrato);
        $this->authorize('updateContract', [$colaborador, $contrato]);

        $data = $request->validate([
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_fin' => ['nullable', 'date'],
            'tipo_contrato' => ['nullable', 'string', 'max:255'],
            'tipo_contrato_otro' => ['nullable', 'string', 'max:255'],
        ]);
        $this->registrarCorreccionHistorial($colaborador, $contrato, 'actualizar_contrato', ['datos' => $data]);

        DB::transaction(function () use ($contrato, $colaborador, $data, $contratoVigencia): void {
            $contratoVigencia->actualizarContrato($colaborador, $contrato, $data);
            $contrato->refresh();
            $contrato->documentos()->get()->each(fn (ColaboradorDocumento $documento) => $documento->update([
                'fecha_documento' => $contrato->fecha_inicio,
                'tipo_contrato' => $contrato->tipo_contrato,
            ]));
        });

        return back()->with('status', 'Contrato actualizado correctamente.');
    }

    /** Elimina un contrato con sus prórrogas, preavisos y documentos. */
    public function destroyContratoHistorial(
        Colaborador $colaborador,
        $contrato,
        ContratoVigenciaService $contratoVigencia,
    ): RedirectResponse {
        $contratoModel = $contrato instanceof ColaboradorContrato
            ? $contrato
            : ($colaborador->contratos()->find($contrato) ?? ColaboradorContrato::find($contrato));

        if (! $contratoModel) {
            return back()->with('status', 'El contrato ya no existe.');
        }

        $this->asegurarPertenece($colaborador, $contratoModel);
        $this->authorize('deleteContractHistory', [$colaborador, $contratoModel]);
        $this->registrarCorreccionHistorial($colaborador, $contratoModel, 'eliminar_contrato');

        $contratoVigencia->eliminarContrato($colaborador, $contratoModel);

        return back()->with('status', 'Contrato y sus registros asociados eliminados definitivamente.');
    }

    /* ─────────────────────────────── PDF ─────────────────────────────── */

    /** Carta de prórroga. ?fecha=YYYY-MM-DD permite forzar la nueva fecha de finalización. */
    public function exportarProrrogaPdf(Request $request, Colaborador $colaborador): HttpResponse
    {
        $this->authorize('viewContract', $colaborador);

        $request->validate(['fecha' => ['nullable', 'date']]);

        $fechaFinEfectiva = $request->input('fecha')
            ?: $this->fechaFinVigente($this->ultimoContrato($colaborador));

        return $this->descargarPdf('prorroga-contrato', $colaborador, [
            'nuevaFechaFinalizacion' => $this->fechaLarga($fechaFinEfectiva) ?? '—',
            'fechaEmision' => $this->fechaLarga(now()),
        ]);
    }

    public function exportarCertificadoLaboralPdf(Colaborador $colaborador): HttpResponse
    {
        $this->authorize('viewContract', $colaborador);

        return $this->descargarPdf(
            'certificado-laboral',
            $colaborador,
            $this->datosCertificado($colaborador, now()),
        );
    }

    /** Igual que el certificado simple, más las funciones de cada cargo ocupado. */
    public function exportarCertificadoLaboralConFuncionesPdf(Colaborador $colaborador): HttpResponse
    {
        $this->authorize('viewContract', $colaborador);

        $hoy = now();

        $cargos = $colaborador->cargos()
            ->reorder()
            ->orderBy('fecha_inicio')
            ->orderBy('id')
            ->get()
            ->map(fn ($c) => [
                ...$c->only(['cargo', 'area', 'perfil', 'estado']),
                'fecha_inicio' => $this->fechaLarga($c->fecha_inicio),
                'fecha_fin' => $this->fechaLarga($this->fechaFinalParaDescarga($c->fecha_fin, $hoy)),
            ]);

        return $this->descargarPdf('certificado-laboral-con-funciones', $colaborador, [
            ...$this->datosCertificado($colaborador, $hoy),
            'cargos' => $cargos,
        ]);
    }

    /** Fecha inicio del primer contrato y fecha fin vigente del último. */
    private function datosCertificado(Colaborador $colaborador, Carbon $hoy): array
    {
        $primerContrato = $colaborador->contratos()->orderBy('fecha_inicio')->orderBy('id')->first();
        $fechaFinRaw = $this->fechaHastaCertificado($this->ultimoContrato($colaborador), $hoy);
        $hoyEs = $hoy->copy()->locale('es');

        return [
            'fechaInicio' => $this->fechaLarga($primerContrato?->fecha_inicio) ?? '—',
            'fechaFin' => $this->fechaLarga($fechaFinRaw) ?? '—',
            'fechaEmision' => $this->fechaLarga($hoy),
            'diaFirma' => $hoyEs->day,
            'mesFirma' => $hoyEs->isoFormat('MMMM'),
            'anioFirma' => $hoyEs->year,
        ];
    }

    /** La vista y el nombre del archivo comparten el mismo prefijo. */
    private function descargarPdf(string $tipo, Colaborador $colaborador, array $datos): HttpResponse
    {
        return Pdf::loadView("gente.{$tipo}-pdf", ['colaborador' => $colaborador, ...$datos])
            ->setPaper('a4', 'portrait')
            ->download("{$tipo}-".str($colaborador->nombre_completo)->slug().'.pdf');
    }

    /** Nunca devuelve una fecha posterior a la fecha de descarga. */
    private function fechaFinalParaDescarga(
        CarbonInterface|string|null $fechaFinal,
        Carbon $fechaDescarga,
    ): ?Carbon {
        return $fechaFinal === null
            ? null
            : Carbon::parse($fechaFinal)->startOfDay()->min($fechaDescarga->copy()->startOfDay());
    }

    private function fechaHastaCertificado(
        ?ColaboradorContrato $contrato,
        Carbon $hoy,
    ): CarbonInterface|string|null {
        $fechaFinVigente = $this->fechaFinVigente($contrato);
        $hoyColombia = $hoy->copy()->setTimezone(self::TIMEZONE_CERTIFICADO)->toDateString();

        if ($fechaFinVigente === null) {
            return Carbon::parse($hoyColombia, self::TIMEZONE_CERTIFICADO);
        }

        $fechaFinDia = $fechaFinVigente instanceof CarbonInterface
            ? $fechaFinVigente->format('Y-m-d')
            : Carbon::parse($fechaFinVigente)->format('Y-m-d');

        if ($fechaFinDia < $hoyColombia) {
            return $fechaFinVigente;
        }

        return $contrato?->fecha_finalizacion ?? Carbon::parse($hoyColombia, self::TIMEZONE_CERTIFICADO);
    }

    /* ───────────────────────────── Auxiliares ────────────────────────── */

    /** Bloquea la escritura si hay finalización confirmada o el colaborador está inactivo. */
    private function asegurarEditable(Colaborador $colaborador): void
    {
        abort_if($colaborador->tieneFinalizacionConfirmada(), 403, 'El contrato ya fue finalizado y no se puede modificar.');
        abort_if(! $colaborador->is_active, 403, 'El colaborador está inactivo y no se puede modificar. Actívelo primero.');
    }

    private function asegurarPertenece(Colaborador $colaborador, Model $registro): void
    {
        abort_if((int) $registro->colaborador_id !== (int) $colaborador->id, 403);

        $contratoId = match (true) {
            $registro instanceof ContratoProrroga,
            $registro instanceof ColaboradorDocumento,
            $registro instanceof Preaviso => $registro->contrato_id,
            default => null,
        };

        abort_if(
            $contratoId && ! $colaborador->contratos()->whereKey($contratoId)->exists(),
            403,
        );
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrarCorreccionHistorial(
        Colaborador $colaborador,
        ?ColaboradorContrato $contrato,
        string $accion,
        array $datos = [],
    ): void {
        $usuario = request()->user();
        if (! $contrato || $contrato->estado === 'activo' || ! $usuario?->hasRole(Role::Administrador->value)) {
            return;
        }

        Log::notice('Corrección administrativa del historial contractual', [
            'usuario_id' => $usuario->id,
            'colaborador_id' => $colaborador->id,
            'contrato_id' => $contrato->id,
            'accion' => $accion,
            'datos' => $datos,
        ]);
    }

    private function ultimoContrato(Colaborador $colaborador): ?ColaboradorContrato
    {
        return $colaborador->contratos()->orderByDesc('fecha_inicio')->orderByDesc('id')->first();
    }

    private function ultimaProrroga(?Relation $prorrogas): ?ContratoProrroga
    {
        return $prorrogas?->where('tipo', 'prorroga')->orderByDesc('fecha_nueva')->orderByDesc('id')->first();
    }

    private function primeraProrroga(Relation $prorrogas): ?ContratoProrroga
    {
        return $prorrogas->where('tipo', 'prorroga')->orderBy('fecha_anterior')->orderBy('id')->first();
    }

    private function inicioProrroga(?ContratoProrroga $prorroga): ?CarbonInterface
    {
        return $prorroga?->fechaInicioEfectiva()
            ?? ($prorroga?->fecha_anterior ? Carbon::parse($prorroga->fecha_anterior)->addDay() : null);
    }

    /** Última prórroga del contrato o, si no tiene, su fecha_fin. */
    private function fechaFinVigente(?ColaboradorContrato $contrato)
    {
        return $this->ultimaProrroga($contrato?->prorrogas())?->fecha_nueva ?? $contrato?->fecha_fin;
    }

    private function formatFecha($valor): ?string
    {
        return $valor instanceof CarbonInterface
            ? $valor->format('Y-m-d')
            : ($valor ? (string) $valor : null);
    }

    /** Ejemplo: "31 de diciembre de 2025". */
    private function fechaLarga($fecha): ?string
    {
        return $fecha ? Carbon::parse($fecha)->locale('es')->isoFormat('D [de] MMMM [de] YYYY') : null;
    }

    private function nombreArchivo(?string $path): ?string
    {
        return $path ? basename($path) : null;
    }

    private function eliminarArchivo(?string $path): void
    {
        if ($path && Storage::disk('private')->exists($path)) {
            if (! Storage::disk('private')->delete($path)) {
                throw new \RuntimeException('No fue posible eliminar el archivo contractual.');
            }
        }
    }
}