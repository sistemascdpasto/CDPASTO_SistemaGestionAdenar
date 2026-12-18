<?php

namespace App\Exports\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Flota\VehiculoKilometroDiario;
use App\Support\MygeotabPlaca;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;

class Inspeccion5sExport implements FromArray, WithColumnWidths, WithDrawings, WithEvents, WithTitle
{
    private const FILA_CRITERIOS_INICIO = 13;

    private const EVIDENCIAS = [
        ['nombre' => 'FOTO 1 – INTERIOR DE CABINA.', 'celda' => 'A31'],
        ['nombre' => 'FOTO 2 – EXTERIOR DEL VEHÍCULO.', 'celda' => 'E31'],
        ['nombre' => 'FOTO 3 – ZONA DE CARGA.', 'celda' => 'J31'],
    ];

    private Collection $criterios;

    private array $rutasFotos = [];

    private array $resultadosPorFila = [];

    /**
     * @param  array<int, array{nombres: string, cedula: string, cargo: string}>  $tripulantes
     */
    public function __construct(
        private readonly VehiculoInspeccion5s $inspeccion,
        private readonly array $tripulantes
    ) {
        $this->inspeccion->loadMissing(['respuestas.criterio', 'modulacionItem', 'usuarioFlota']);
        $this->criterios = $this->inspeccion->respuestas->keyBy(function ($respuesta): string {
            $claves = [
                1 => 's1_c1', 2 => 's1_c2',
                3 => 's2_c1', 4 => 's2_c2',
                5 => 's3_c1', 6 => 's3_c2', 7 => 's3_c3',
                8 => 's4_c1', 9 => 's4_c2',
                10 => 's5_c1', 11 => 's5_c2',
            ];

            return $claves[(int) ($respuesta->criterio?->orden ?? 0)] ?? '';
        });

        $this->inspeccion->loadMissing('evidenciasRelativas');
        $rutasEvidencias = $this->inspeccion->evidenciasRelativas
            ->pluck('archivo_path')
            ->values()
            ->all();
        foreach (self::EVIDENCIAS as $indice => $evidencia) {
            $path = $rutasEvidencias[$indice] ?? null;
            $this->rutasFotos[$indice] = $this->esImagenDisponible($path) ? $path : null;
        }
    }

    public function title(): string
    {
        return 'Inspección 5S';
    }

    public function array(): array
    {
        $this->resultadosPorFila = [];

        $filas = [
            $this->fila([1 => 'FORMULARIO DE INSPECCIÓN 5S – FLOTA DE VEHÍCULOS.']),
            $this->fila([1 => 'ADENAR S.A.S.']),
            $this->fila([1 => 'Operación de transporte –']),
            $this->fila([]),
            $this->fila([1 => '1. INFORMACIÓN GENERAL']),
            $this->fila([
                1 => 'Nombre del conductor',
                2 => $this->inspeccion->colaborador_nombres ?: '—',
                7 => 'Placa del vehículo',
                8 => $this->inspeccion->placa,
            ]),
            $this->fila([
                1 => 'Tripulación',
                2 => $this->nombresTripulacion(),
                7 => 'Fecha de inspección',
                8 => $this->inspeccion->fecha->format('d/m/Y'),
            ]),
            $this->fila([
                1 => 'Kilometraje actual',
                2 => $this->inspeccion->kilometraje_actual !== null
                    ? number_format($this->inspeccion->kilometraje_actual, 0, ',', '.').' km'
                    : '—',
                7 => 'Centro de distribución',
                8 => strtoupper($this->inspeccion->centro),
            ]),
            $this->fila([
                1 => 'Ruta',
                2 => $this->rutaPlaneada(),
                7 => 'Kilómetros recorridos hoy',
                8 => $this->kilometrosRecorridosDia() !== null
                    ? number_format($this->kilometrosRecorridosDia(), 2, ',', '.').' km'
                    : 'Sin datos MyGeotab',
            ]),
            $this->fila([]),
            $this->fila([1 => '2. EVALUACIÓN DE LAS 5S']),
            $this->fila([
                1 => 'N.º',
                2 => 'Etapa 5S',
                4 => 'Criterio de inspección',
                8 => 'Resultado',
                10 => 'Observación / acción correctiva',
                12 => 'Responsable / fecha',
            ]),
        ];

        $catalogo = VehiculoInspeccion5s::CRITERIOS;
        foreach ($catalogo as $key => $metadata) {
            $filaExcel = self::FILA_CRITERIOS_INICIO + count($this->resultadosPorFila);
            $criterio = $this->criterios->get($key);
            $resultado = $criterio?->resultado;
            $this->resultadosPorFila[$filaExcel] = $resultado;

            $responsableFecha = $criterio
                ? trim(($this->inspeccion->usuarioFlota?->name
                    ?? $this->inspeccion->colaborador_nombres
                    ?? '—')."\n".($criterio->updated_at?->format('d/m/Y H:i') ?? '—'))
                : '—';

            $filas[] = $this->fila([
                1 => count($this->resultadosPorFila),
                2 => $metadata['etapa'],
                4 => $metadata['descripcion'],
                8 => $resultado === null ? 'SIN REGISTRO' : ($resultado ? 'CUMPLE' : 'NO CUMPLE'),
                10 => $resultado === false ? ($criterio->accion_correctiva ?: '—') : '—',
                12 => $responsableFecha,
            ]);
        }

        $criteriosEvaluados = $this->criterios->filter(fn ($criterio) => $criterio->resultado !== null);
        $totalEvaluados = $criteriosEvaluados->count();
        $cumplen = $criteriosEvaluados->filter(fn ($criterio) => $criterio->resultado === true)->count();
        $noCumplen = $criteriosEvaluados->filter(fn ($criterio) => $criterio->resultado === false)->count();
        $porcentaje = $totalEvaluados > 0 ? round(($cumplen / $totalEvaluados) * 100, 2) : 0;

        $filas[] = $this->fila([]);
        $filas[] = $this->fila([1 => '3. RESULTADO DE LA INSPECCIÓN']);
        $filas[] = $this->fila([
            1 => 'Total de criterios evaluados',
            4 => $totalEvaluados,
            6 => 'Criterios que cumplen',
            8 => $cumplen,
            10 => 'Criterios que no cumplen',
            12 => $noCumplen,
        ]);
        $filas[] = $this->fila([
            1 => 'Porcentaje de cumplimiento',
            7 => number_format($porcentaje, 2, ',', '.').'%',
        ]);
        $filas[] = $this->fila([]);
        $filas[] = $this->fila([1 => '4. EVIDENCIA FOTOGRÁFICA']);

        $filas[] = $this->fila([
            1 => self::EVIDENCIAS[0]['nombre'],
            5 => self::EVIDENCIAS[1]['nombre'],
            10 => self::EVIDENCIAS[2]['nombre'],
        ]);

        for ($fila = 31; $fila <= 40; $fila++) {
            $filas[] = $this->fila([]);
        }

        foreach (self::EVIDENCIAS as $indice => $evidencia) {
            if ($this->rutasFotos[$indice] === null) {
                $filas[30][[1, 5, 10][$indice] - 1] = 'SIN EVIDENCIA REGISTRADA';
            }
        }

        $filas[] = $this->fila([]);
        $filas[] = $this->fila([1 => '5. FIRMAS']);
        $filas[] = $this->fila([
            1 => 'Nombre del conductor',
            8 => 'Nombre del revisor de Flota',
        ]);
        $filas[] = $this->fila([]);
        $filas[] = $this->fila([]);
        $filas[] = $this->fila([]);
        $filas[] = $this->fila([
            1 => $this->inspeccion->colaborador_nombres ?: '—',
            8 => $this->inspeccion->usuarioFlota?->name ?: '—',
        ]);

        return $filas;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 8,
            'B' => 12,
            'C' => 12,
            'D' => 14,
            'E' => 14,
            'F' => 14,
            'G' => 14,
            'H' => 12,
            'I' => 12,
            'J' => 15,
            'K' => 15,
            'L' => 16,
            'M' => 16,
        ];
    }

    public function drawings(): array
    {
        $drawings = [];

        $logoPath = public_path('images/adenarLogo.jpg');
        if (is_file($logoPath)) {
            $logo = new Drawing();
            $logo->setName('ADENAR S.A.S.');
            $logo->setCoordinates('J1');
            $logo->setOffsetX(8);
            $logo->setOffsetY(4);
            $logo->setResizeProportional(true);
            $logo->setWidthAndHeight(190, 65);
            $logo->setPath($logoPath);
            $drawings[] = $logo;
        }

        foreach (self::EVIDENCIAS as $indice => $evidencia) {
            $path = $this->rutasFotos[$indice];
            if ($path === null) {
                continue;
            }

            $fullPath = Storage::disk('public')->path($path);
            $imageInfo = getimagesize($fullPath);
            if ($imageInfo === false) {
                continue;
            }

            if ($imageInfo[2] === IMAGETYPE_WEBP) {
                $drawing = MemoryDrawing::fromString(Storage::disk('public')->get($path));
                $drawing
                    ->setRenderingFunction(MemoryDrawing::RENDERING_PNG)
                    ->setMimeType(MemoryDrawing::MIMETYPE_PNG);
            } else {
                $drawing = new Drawing();
                $drawing->setPath($fullPath);
            }

            $drawing->setName($evidencia['nombre']);
            $drawing->setCoordinates($evidencia['celda']);
            $drawing->setOffsetX(8);
            $drawing->setOffsetY(6);
            $drawing->setResizeProportional(true);
            $drawing->setWidthAndHeight(380, 210);
            $drawings[] = $drawing;
        }

        $firmaConductorPath = $this->inspeccion->firma_conductor;
        if (is_string($firmaConductorPath) && $firmaConductorPath !== '' && Storage::disk('public')->exists($firmaConductorPath)) {
            $firmaConductor = new Drawing();
            $firmaConductor->setName('Firma del conductor');
            $firmaConductor->setCoordinates('A44');
            $firmaConductor->setOffsetX(20);
            $firmaConductor->setOffsetY(4);
            $firmaConductor->setResizeProportional(true);
            $firmaConductor->setWidthAndHeight(300, 75);
            $firmaConductor->setPath(Storage::disk('public')->path($firmaConductorPath));
            $drawings[] = $firmaConductor;
        }

        $firmaFlotaPath = $this->inspeccion->firma_flota;
        if (is_string($firmaFlotaPath) && $firmaFlotaPath !== '' && Storage::disk('public')->exists($firmaFlotaPath)) {
            $firmaFlota = new Drawing();
            $firmaFlota->setName('Firma de revisión de Flota');
            $firmaFlota->setCoordinates('H44');
            $firmaFlota->setOffsetX(20);
            $firmaFlota->setOffsetY(4);
            $firmaFlota->setResizeProportional(true);
            $firmaFlota->setWidthAndHeight(300, 75);
            $firmaFlota->setPath(Storage::disk('public')->path($firmaFlotaPath));
            $drawings[] = $firmaFlota;
        }

        return $drawings;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $rellenoVerde = [
                    'fillType' => Fill::FILL_GRADIENT_LINEAR,
                    'rotation' => 0,
                    'startColor' => ['rgb' => '064E3B'],
                    'endColor' => ['rgb' => '059669'],
                ];

                foreach (['A1:I1', 'A2:I2', 'A3:I3', 'J1:M3', 'A5:M5', 'A11:M11', 'A25:M25', 'A29:M29', 'A41:M41', 'A42:M42', 'A43:F43', 'H43:M43', 'A44:F46', 'H44:M46', 'A47:F47', 'H47:M47'] as $rango) {
                    $sheet->mergeCells($rango);
                }

                foreach (range(6, 9) as $fila) {
                    $sheet->mergeCells("B{$fila}:F{$fila}");
                    $sheet->mergeCells("H{$fila}:M{$fila}");
                }

                foreach (range(12, 23) as $fila) {
                    foreach (['B:C', 'D:G', 'H:I', 'J:K', 'L:M'] as $columnas) {
                        [$inicio, $fin] = explode(':', $columnas);
                        $sheet->mergeCells("{$inicio}{$fila}:{$fin}{$fila}");
                    }
                }

                foreach (['A26:C26', 'D26:E26', 'F26:G26', 'H26:I26', 'J26:K26', 'L26:M26', 'A27:F27', 'G27:M27'] as $rango) {
                    $sheet->mergeCells($rango);
                }

                $sheet->mergeCells('A30:D30');
                $sheet->mergeCells('E30:I30');
                $sheet->mergeCells('J30:M30');
                $sheet->mergeCells('A31:D40');
                $sheet->mergeCells('E31:I40');
                $sheet->mergeCells('J31:M40');

                $sheet->getStyle('A1:M3')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 12],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => $rellenoVerde,
                ]);
                $sheet->getStyle('A1')->getFont()->setSize(16);
                $sheet->getStyle('A2')->getFont()->setSize(13);
                $sheet->getStyle('A3')->getFont()->setSize(10);

                foreach (['A5:M5', 'A11:M11', 'A25:M25', 'A29:M29'] as $rango) {
                    $sheet->getStyle($rango)->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                        'fill' => $rellenoVerde,
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
                    ]);
                }

                $sheet->getStyle('A6:A9')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => '064E3B']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF3F8']],
                ]);
                $sheet->getStyle('G6:G9')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => '064E3B']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF3F8']],
                ]);
                $sheet->getStyle('A6:M9')->applyFromArray([
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);

                $sheet->getStyle('A12:M12')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'fill' => $rellenoVerde,
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
                ]);
                $sheet->getStyle('A13:M23')->applyFromArray([
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);
                $sheet->getStyle('A13:A23')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('H13:I23')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                foreach ($this->resultadosPorFila as $fila => $resultado) {
                    $color = $resultado === true ? 'E2F0D9' : ($resultado === false ? 'FCE4D6' : 'E7E6E6');
                    $sheet->getStyle("H{$fila}:I{$fila}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $color]],
                    ]);
                }

                $sheet->getStyle('A26:M27')->applyFromArray([
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);
                foreach (['A26:C26', 'F26:G26', 'J26:K26', 'A27:F27'] as $rango) {
                    $sheet->getStyle($rango)->getFont()->setBold(true);
                    $sheet->getStyle($rango)->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('EEF3F8');
                }
                $sheet->getStyle('G27:M27')->getFont()->applyFromArray([
                    'bold' => true,
                    'size' => 14,
                    'color' => ['rgb' => '064E3B'],
                ]);

                foreach (['A30:D30', 'E30:I30', 'J30:M30'] as $rango) {
                    $sheet->getStyle($rango)->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                        'fill' => $rellenoVerde,
                    ]);
                }
                $sheet->getStyle('A31:M40')->applyFromArray([
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'font' => ['italic' => true, 'color' => ['rgb' => '666666']],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_DASHED, 'color' => ['rgb' => '9EADBA']]],
                ]);

                $sheet->getStyle('A42:M42')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => $rellenoVerde,
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']]],
                ]);
                $sheet->getStyle('A43:M43')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => '064E3B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF3F8']],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);
                $sheet->getStyle('A44:M46')->applyFromArray([
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);
                $sheet->getStyle('A47:M47')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => '064E3B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'C7D0D9']]],
                ]);

                $sheet->getRowDimension(1)->setRowHeight(30);
                $sheet->getRowDimension(2)->setRowHeight(23);
                $sheet->getRowDimension(3)->setRowHeight(20);
                foreach (range(6, 9) as $fila) {
                    $sheet->getRowDimension($fila)->setRowHeight(30);
                }
                $sheet->getRowDimension(12)->setRowHeight(34);
                foreach (range(13, 23) as $fila) {
                    $sheet->getRowDimension($fila)->setRowHeight(48);
                }
                $sheet->getRowDimension(30)->setRowHeight(30);
                foreach (range(31, 40) as $fila) {
                    $sheet->getRowDimension($fila)->setRowHeight(18);
                }
                $sheet->getRowDimension(42)->setRowHeight(30);
                $sheet->getRowDimension(43)->setRowHeight(24);
                foreach (range(44, 46) as $fila) {
                    $sheet->getRowDimension($fila)->setRowHeight(24);
                }
                $sheet->getRowDimension(47)->setRowHeight(30);

                $sheet->getPageSetup()
                    ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToPage(true)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
                $sheet->getPageSetup()->setPrintArea('A1:M47');
                $sheet->freezePane('A13');
            },
        ];
    }

    private function fila(array $valores): array
    {
        $fila = array_fill(0, 13, null);
        foreach ($valores as $columna => $valor) {
            $fila[$columna - 1] = $valor;
        }

        return $fila;
    }

    private function esImagenDisponible(mixed $path): bool
    {
        if (! is_string($path) || $path === '' || ! Storage::disk('public')->exists($path)) {
            return false;
        }

        $informacion = @getimagesize(Storage::disk('public')->path($path));
        if ($informacion === false) {
            return false;
        }

        return in_array($informacion[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)
            && ($informacion[2] !== IMAGETYPE_WEBP || function_exists('imagecreatefromstring'));
    }

    private function nombresTripulacion(): string
    {
        $cedulaConductor = trim((string) $this->inspeccion->colaborador_cedula);
        $nombreConductor = mb_strtolower(trim((string) $this->inspeccion->colaborador_nombres));

        return collect($this->tripulantes)
            ->reject(fn (array $miembro) => (
                $cedulaConductor !== '' && trim($miembro['cedula']) === $cedulaConductor
            ) || (
                $nombreConductor !== '' && mb_strtolower(trim($miembro['nombres'])) === $nombreConductor
            ))
            ->map(fn (array $miembro) => ($miembro['cargo'] ?? '') === 'Conductor de rescate'
                ? $miembro['nombres'].' (Conductor de rescate)'
                : $miembro['nombres'])
            ->filter()
            ->implode(', ') ?: '—';
    }

    private function kilometrosRecorridosDia(): ?float
    {
        $registro = VehiculoKilometroDiario::query()
            ->whereDate('fecha', $this->inspeccion->fecha->toDateString())
            ->get(['placa', 'distancia_km'])
            ->first(function (VehiculoKilometroDiario $kilometros): bool {
                return MygeotabPlaca::normalizar($kilometros->placa)
                    === MygeotabPlaca::normalizar($this->inspeccion->placa);
            });

        return $registro ? round((float) $registro->distancia_km, 2) : null;
    }

    private function rutaPlaneada(): string
    {
        return collect($this->inspeccion->modulacionItem?->viajes ?? [])
            ->flatMap(function ($viaje): array {
                if (! is_array($viaje)) {
                    return [];
                }

                $destinos = $viaje['destinos'] ?? [];
                if ($destinos === []) {
                    $destinos = [[
                        'lugares' => $viaje['lugares'] ?? '',
                        'barrio' => $viaje['barrio'] ?? '',
                    ]];
                }

                return $destinos;
            })
            ->map(fn (array $destino) => collect([
                trim((string) ($destino['lugares'] ?? '')),
                trim((string) ($destino['barrio'] ?? '')),
            ])->filter()->implode(' - '))
            ->filter()
            ->unique()
            ->implode(', ') ?: '—';
    }
}
