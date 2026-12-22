<?php

namespace App\Http\Controllers\Reparto;

use App\Http\Controllers\Controller;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Reparto\Sac;
use App\Support\HojaCalculo;
use App\Support\PlanPremiacionSupport;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SacController extends Controller
{
    /**
     * Mapeo de variantes de encabezados a columnas de la base de datos.
     */
    private const COLUMN_MAP = [
        'año'                      => 'anio',
        'ano'                      => 'anio',
        'anio'                     => 'anio',
        'year'                     => 'anio',

        'numero de caso estandar'  => 'numero_caso_estandar',
        'numero caso estandar'     => 'numero_caso_estandar',
        'num caso estandar'        => 'numero_caso_estandar',
        'numero_caso_estandar'     => 'numero_caso_estandar',
        'caso estandar'            => 'numero_caso_estandar',
        'caso'                     => 'numero_caso_estandar',

        'nombre de la cuenta'      => 'nombre_cuenta',
        'nombre cuenta'            => 'nombre_cuenta',
        'nombre_cuenta'            => 'nombre_cuenta',
        'cuenta'                   => 'nombre_cuenta',

        'nombre del contacto'      => 'nombre_contacto',
        'nombre contacto'          => 'nombre_contacto',
        'nombre_contacto'          => 'nombre_contacto',
        'contacto'                 => 'nombre_contacto',

        'fecha'                    => 'fecha',

        'descripción'              => 'descripcion',
        'descripcion'              => 'descripcion',

        'fecha resuelto'           => 'fecha_resuelto',
        'fecha_resuelto'           => 'fecha_resuelto',

        'comentario'               => 'comentario',

        'aplica'                   => 'aplica',

        'mes'                      => 'mes',

        'subcategoria'             => 'subcategoria',
        'sub categoría'            => 'subcategoria',
        'sub_categoria'            => 'subcategoria',

        'motivo queja'             => 'motivo_queja',
        'motivo_queja'             => 'motivo_queja',

        'placa'                    => 'placa',

        'responsable'              => 'responsable',

        'documento de transporte'  => 'documento_transporte',
        'documento transporte'     => 'documento_transporte',
        'doc transporte'           => 'documento_transporte',
        'documento_transporte'     => 'documento_transporte',

        'plan de accion'           => 'plan_accion',
        'plan de acción'           => 'plan_accion',
        'plan_accion'              => 'plan_accion',

        'tiempo de cierre caso'    => 'tiempo_cierre_caso',
        'tiempo cierre caso'       => 'tiempo_cierre_caso',
        'tiempo_cierre_caso'       => 'tiempo_cierre_caso',

        '% si/no'                  => 'porcentaje_si_no',
        '% si / no'                => 'porcentaje_si_no',
        'porcentaje si/no'         => 'porcentaje_si_no',
        'porcentaje_si_no'         => 'porcentaje_si_no',

        'cumplimiento cierre'      => 'cumplimiento_cierre',
        'cumplimiento_cierre'      => 'cumplimiento_cierre',

        'ytd'                      => 'ytd',

        'hora'                     => 'hora',
    ];

    public function index(Request $request): Response
    {
        $search = trim($request->input('search', ''));
        $mes = trim($request->input('mes', ''));
        $anio = trim($request->input('anio', ''));
        $subcategoria = trim($request->input('subcategoria', ''));
        $responsable = trim($request->input('responsable', ''));

        $query = Sac::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('numero_caso_estandar', 'like', "%{$search}%")
                  ->orWhere('nombre_cuenta', 'like', "%{$search}%")
                  ->orWhere('nombre_contacto', 'like', "%{$search}%")
                  ->orWhere('descripcion', 'like', "%{$search}%")
                  ->orWhere('responsable', 'like', "%{$search}%")
                  ->orWhere('placa', 'like', "%{$search}%")
                  ->orWhere('documento_transporte', 'like', "%{$search}%")
                  ->orWhere('motivo_queja', 'like', "%{$search}%");
            });
        }

        if ($mes !== '') {
            $query->where('mes', $mes);
        }

        if ($anio !== '') {
            $query->where('anio', $anio);
        }

        if ($subcategoria !== '') {
            $query->where('subcategoria', $subcategoria);
        }

        if ($responsable !== '') {
            $query->where('responsable', $responsable);
        }

        $registros = $query->orderBy('fecha', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(15)
            ->withQueryString();

        // KPIs
        $totalCasos = Sac::count();
        $casosResueltos = Sac::whereNotNull('fecha_resuelto')->count();
        $casosConDocumento = Sac::whereNotNull('documento_transporte')
            ->whereRaw("TRIM(documento_transporte) <> ''")
            ->count();
        $porcentajeConDocumento = $totalCasos > 0 ? round(($casosConDocumento / $totalCasos) * 100, 1) : 0;

        // Opciones para filtros
        $anios = Sac::whereNotNull('anio')->where('anio', '!=', '')->distinct()->pluck('anio')->sort()->values();
        $meses = Sac::whereNotNull('mes')->where('mes', '!=', '')->distinct()->pluck('mes')->filter()->values();
        $subcategorias = Sac::whereNotNull('subcategoria')->where('subcategoria', '!=', '')->distinct()->pluck('subcategoria')->filter()->values();
        $responsables = Sac::whereNotNull('responsable')->where('responsable', '!=', '')->distinct()->pluck('responsable')->filter()->values();

        return Inertia::render('reparto/sac/index', [
            'registros' => $registros,
            'filters'   => [
                'search'       => $search,
                'mes'          => $mes,
                'anio'         => $anio,
                'subcategoria' => $subcategoria,
                'responsable'  => $responsable,
            ],
            'options'   => [
                'anios'         => $anios,
                'meses'         => $meses,
                'subcategorias' => $subcategorias,
                'responsables'  => $responsables,
            ],
            'kpis'      => [
                'total'                    => $totalCasos,
                'resueltos'                => $casosResueltos,
                'con_documento'            => $casosConDocumento,
                'porcentaje_con_documento' => $porcentajeConDocumento,
            ],
        ]);
    }

    public function importar(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls,csv|max:20480',
            'mes' => 'required|integer|between:1,12',
            'anio' => 'required|integer|between:2000,2099',
        ], [
            'archivo.required' => 'Debe seleccionar un archivo Excel o CSV.',
            'archivo.mimes'    => 'El archivo debe tener formato .xlsx, .xls o .csv.',
            'archivo.max'      => 'El archivo no debe pesar más de 20MB.',
            'mes.required'     => 'Seleccione el mes de la modulación.',
            'mes.between'      => 'El mes debe estar entre 1 y 12.',
            'anio.required'    => 'Seleccione el año de la modulación.',
            'anio.between'     => 'El año debe estar entre 2000 y 2099.',
        ]);

        $file = $request->file('archivo');
        $path = $file->getRealPath();

        try {
            $spreadsheet = HojaCalculo::cargar($path);
            $worksheet = $spreadsheet->getActiveSheet();
            $rows = HojaCalculo::filas($worksheet, true, true);
        } catch (\Exception $e) {
            Log::error('Error cargando Excel SAC: ' . $e->getMessage());
            return redirect()->back()->withErrors(['archivo' => 'Error al leer el archivo Excel: ' . $e->getMessage()]);
        }

        if (empty($rows) || count($rows) < 2) {
            return redirect()->back()->withErrors(['archivo' => 'El archivo Excel está vacío o no contiene filas de datos.']);
        }

        // Fila 1: Encabezados
        $headerRow = array_shift($rows);
        $columnIndexMap = [];

        $mappedFields = []; // track which DB field has already been claimed by an earlier column
        foreach ($headerRow as $colLetter => $headerName) {
            $normHeader = $this->normalizeHeader((string) $headerName);
            $field = self::COLUMN_MAP[$normHeader] ?? $this->fuzzyMatchHeader($normHeader);
            if ($field && !isset($mappedFields[$field])) {
                $columnIndexMap[$colLetter] = $field;
                $mappedFields[$field] = $colLetter;
            }
        }

        if (empty($columnIndexMap)) {
            return redirect()->back()->withErrors(['archivo' => 'No se reconocieron las columnas requeridas en el encabezado del archivo.']);
        }

        if (!in_array('documento_transporte', $columnIndexMap, true)) {
            return redirect()->back()->withErrors([
                'archivo' => 'El archivo debe incluir la columna Documento de transporte.',
            ]);
        }

        $mesModulacion = (int) $validated['mes'];
        $anioModulacion = (int) $validated['anio'];
        $modulacionIds = Modulacion::query()
            ->whereIn(PlanPremiacionSupport::monthExpression()('fecha'), [$mesModulacion])
            ->whereYear('fecha', $anioModulacion)
            ->pluck('id');
        $itemsPorDocumento = [];

        if ($modulacionIds->isNotEmpty()) {
            $items = ModulacionItem::query()
                ->whereIn('modulacion_id', $modulacionIds)
                ->get(['id', 'modulacion_id', 'doc_tras']);

            foreach ($items as $item) {
                $documento = PlanPremiacionSupport::normalizeKey($item->doc_tras ?? '');
                if ($documento !== '') {
                    $itemsPorDocumento[$documento][] = $item;
                }
            }
        }

        $filasTotalesPatrones = [
            'etiquetas de fila', 'etiquetas de columna',
            'total general', 'gran total', 'subtotal',
            'total ', '(en blanco)',
        ];

        $nuevos = 0;
        $batchData = [];
        $erroresRelacion = [];
        $numeroFila = 2;

        foreach ($rows as $row) {
            $filaActual = $numeroFila++;
            $hasData = false;
            foreach ($row as $val) {
                if ($val !== null && trim((string)$val) !== '') {
                    $hasData = true;
                    break;
                }
            }
            if (!$hasData) continue;

            $primerValor = mb_strtolower(trim((string)(reset($row) ?? '')), 'UTF-8');
            $primerValor = strtr($primerValor, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
            $esFila_total = false;
            foreach ($filasTotalesPatrones as $patron) {
                if (str_starts_with($primerValor, $patron) || $primerValor === rtrim($patron)) {
                    $esFila_total = true;
                    break;
                }
            }
            if ($esFila_total) continue;

            $record = [];
            foreach ($columnIndexMap as $colLetter => $field) {
                $rawVal = $row[$colLetter] ?? null;
                $record[$field] = $this->castValue($field, $rawVal);
            }

            $documento = PlanPremiacionSupport::normalizeKey($record['documento_transporte'] ?? '');
            if ($documento === '') {
                $erroresRelacion[] = "Fila {$filaActual}: falta el documento de transporte.";
                continue;
            }

            $itemsCoincidentes = $itemsPorDocumento[$documento] ?? [];
            if ($itemsCoincidentes === []) {
                $erroresRelacion[] = "Fila {$filaActual}: el documento {$record['documento_transporte']} no existe en la Modulación de {$mesModulacion}/{$anioModulacion}.";
                continue;
            }

            $modulacionesCoincidentes = array_unique(array_map(
                fn ($item) => (int) $item->modulacion_id,
                $itemsCoincidentes
            ));
            if (count($modulacionesCoincidentes) !== 1) {
                $erroresRelacion[] = "Fila {$filaActual}: el documento {$record['documento_transporte']} aparece en varias modulaciones del período.";
                continue;
            }

            $record['mes'] = (string) $mesModulacion;
            $record['anio'] = (string) $anioModulacion;
            $record['modulacion_id'] = reset($modulacionesCoincidentes);
            $record['modulacion_item_id'] = count($itemsCoincidentes) === 1
                ? (int) $itemsCoincidentes[0]->id
                : null;

            $record['created_at'] = now();
            $record['updated_at'] = now();

            $batchData[] = $record;
            $nuevos++;
        }

        if ($erroresRelacion !== []) {
            return redirect()->back()->withErrors([
                'archivo' => 'No se importó el archivo: '.implode(' ', array_slice($erroresRelacion, 0, 10)),
            ]);
        }

        if (!empty($batchData)) {
            DB::transaction(function () use ($batchData) {
                foreach (array_chunk($batchData, 200) as $chunk) {
                    Sac::insert($chunk);
                }
            });
        }

        return redirect()->back()->with(
            'success',
            "Se importaron exitosamente {$nuevos} registros de SAC para la modulación {$validated['mes']}/{$validated['anio']}."
        );
    }

    public function plantilla(): StreamedResponse
    {
        $headers = [
            'AÑO', 'NUMERO DE CASO ESTANDAR', 'NOMBRE DE LA CUENTA', 'NOMBRE DEL CONTACTO',
            'FECHA', 'DESCRIPCIÓN', 'FECHA RESUELTO', 'COMENTARIO', 'APLICA', 'MES',
            'SUBCATEGORIA', 'MOTIVO QUEJA', 'PLACA', 'RESPONSABLE', 'DOCUMENTO DE TRANSPORTE',
            'PLAN DE ACCION', 'TIEMPO DE CIERRE CASO', '% SI/NO', 'CUMPLIMIENTO CIERRE', 'YTD', 'hora',
        ];

        return response()->streamDownload(function () use ($headers) {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('SAC');

            $colIndex = 1;
            foreach ($headers as $header) {
                $sheet->setCellValueByColumnAndRow($colIndex++, 1, $header);
            }

            $sampleRow = [
                '2026', 'CAS-1001-A', 'Distribuidora Ejemplo S.A.S.', 'Juan Pérez',
                '2026-09-01', 'Novedad en entrega de pedido', '2026-09-02', 'Atendido oportunamente',
                'SI', 'Septiembre', 'Entrega Errónea', 'Error en mercancía', 'AAA123', 'Carlos Rodríguez',
                'DOC-98765', 'Reemplazo de producto', '24', '100%', 'A TIEMPO', 'SI', '14:30',
            ];

            $colIndex = 1;
            foreach ($sampleRow as $val) {
                $sheet->setCellValueByColumnAndRow($colIndex++, 2, $val);
            }

            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'plantilla_sac.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function exportar(Request $request): StreamedResponse
    {
        $search = trim($request->input('search', ''));
        $mes = trim($request->input('mes', ''));
        $anio = trim($request->input('anio', ''));
        $subcategoria = trim($request->input('subcategoria', ''));
        $responsable = trim($request->input('responsable', ''));

        $query = Sac::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('numero_caso_estandar', 'like', "%{$search}%")
                  ->orWhere('nombre_cuenta', 'like', "%{$search}%")
                  ->orWhere('nombre_contacto', 'like', "%{$search}%")
                  ->orWhere('descripcion', 'like', "%{$search}%")
                  ->orWhere('responsable', 'like', "%{$search}%")
                  ->orWhere('placa', 'like', "%{$search}%")
                  ->orWhere('documento_transporte', 'like', "%{$search}%")
                  ->orWhere('motivo_queja', 'like', "%{$search}%");
            });
        }

        if ($mes !== '') $query->where('mes', $mes);
        if ($anio !== '') $query->where('anio', $anio);
        if ($subcategoria !== '') $query->where('subcategoria', $subcategoria);
        if ($responsable !== '') $query->where('responsable', $responsable);

        $registros = $query->orderBy('fecha', 'desc')->get();

        return response()->streamDownload(function () use ($registros) {
            $out = fopen('php://output', 'w');
            fputs($out, "\xEF\xBB\xBF");

            fputcsv($out, [
                'ID', 'AÑO MODULACIÓN', 'NUMERO DE CASO ESTANDAR', 'NOMBRE DE LA CUENTA', 'NOMBRE DEL CONTACTO',
                'FECHA', 'DESCRIPCIÓN', 'FECHA RESUELTO', 'COMENTARIO', 'APLICA', 'MES MODULACIÓN',
                'SUBCATEGORIA', 'MOTIVO QUEJA', 'PLACA', 'RESPONSABLE EXCEL',
                'DOCUMENTO DE TRANSPORTE', 'PLAN DE ACCION', 'TIEMPO DE CIERRE CASO',
                '% SI/NO', 'CUMPLIMIENTO CIERRE', 'YTD', 'HORA',
            ], ';');

            foreach ($registros as $r) {
                fputcsv($out, [
                    $r->id, $r->anio, $r->numero_caso_estandar, $r->nombre_cuenta, $r->nombre_contacto,
                    $r->fecha ? $r->fecha->format('Y-m-d') : '',
                    $r->descripcion,
                    $r->fecha_resuelto ? $r->fecha_resuelto->format('Y-m-d') : '',
                    $r->comentario, $r->aplica, $r->mes, $r->subcategoria, $r->motivo_queja,
                    $r->placa, $r->responsable, $r->documento_transporte,
                    $r->plan_accion, $r->tiempo_cierre_caso, $r->porcentaje_si_no,
                    $r->cumplimiento_cierre, $r->ytd, $r->hora,
                ], ';');
            }

            fclose($out);
        }, 'sac_export.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function limpiar(): RedirectResponse
    {
        Sac::truncate();
        return redirect()->back()->with('success', 'Todos los registros de SAC han sido eliminados.');
    }

    // =========================================================================
    // HELPERS DE NORMALIZACIÓN Y CASTEO
    // =========================================================================

    private function normalizeHeader(string $str): string
    {
        $str = mb_strtolower(trim($str), 'UTF-8');
        $str = strtr($str, ['á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ñ'=>'n', 'ü'=>'u']);
        return preg_replace('/\s+/', ' ', $str);
    }

    private function fuzzyMatchHeader(string $normHeader): ?string
    {
        if (mb_strlen($normHeader) > 60) return null;

        foreach (self::COLUMN_MAP as $key => $field) {
            $normKey = $this->normalizeHeader($key);
            if ($normKey === $normHeader) return $field;
            if (mb_strlen($normKey) > 4 && (str_contains($normHeader, $normKey) || str_contains($normKey, $normHeader))) {
                return $field;
            }
        }
        return null;
    }

    private function castValue(string $field, mixed $val): mixed
    {
        if ($val === null) return null;
        $valStr = trim((string) $val);
        if ($valStr === '') return null;

        if (in_array($field, ['fecha', 'fecha_resuelto'])) {
            if (is_numeric($val)) {
                try {
                    return ExcelDate::excelToDateTimeObject($val)->format('Y-m-d');
                } catch (\Exception $e) {
                    return null;
                }
            }
            try {
                return Carbon::parse($valStr)->format('Y-m-d');
            } catch (\Exception $e) {
                return null;
            }
        }

        // Truncate strings that exceed the 255-char column limit.
        if (mb_strlen($valStr) > 255) {
            $valStr = mb_substr($valStr, 0, 255);
        }

        return $valStr;
    }
}
