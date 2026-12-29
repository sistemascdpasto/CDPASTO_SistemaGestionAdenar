<?php

namespace App\Exports\Flota;

use App\Models\Flota\ActaTaller;
use App\Models\Flota\ActaTallerEvidencia;
use App\Models\Flota\ActaTallerNovedad;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithDrawings;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;

class ActaTallerCompletaExport implements FromArray, WithColumnWidths, WithDrawings, WithEvents, WithHeadings
{
    private const PHOTOS_PER_ROW = 4;
    private const PHOTO_WIDTH = 76;
    private const PHOTO_HEIGHT = 52;
    private const PHOTO_ROW_HEIGHT = 58;
    private const SIGNATURE_HEIGHT = 30;
    private const SIGNATURE_ROW_HEIGHT = 44;

    private array $rows;
    private array $signaturesByRow = [];
    private array $photosByRow = [];

    public function __construct(ActaTaller $acta, string $centro)
    {
        $novedades = $acta->novedades;
        $filasNovedades = $novedades->isEmpty() ? [null] : $novedades;

        $this->rows = [];

        foreach ($filasNovedades as $index => $novedad) {
            $row = $index + 2;
            $esPrimeraFila = $index === 0;
            $this->rows[] = $this->mapearFila($acta, $centro, $novedad, $esPrimeraFila);

            $this->signaturesByRow[$row] = $esPrimeraFila ? [
                'entrega' => $acta->firma_entrega,
                'recibe' => $acta->firma_recibe,
            ] : [];

            $this->photosByRow[$row] = [
                'generales' => $esPrimeraFila
                    ? $this->imagenes($acta->evidencias->whereNull('novedad_id'))
                    : [],
                'novedad' => $novedad
                    ? $this->imagenes($novedad->evidencias)
                    : [],
            ];
        }
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'N.º Acta',
            'Centro',
            'Placa',
            'Fecha de ingreso',
            'Fecha estimada de solución',
            'Fecha de cierre',
            'Kilometraje de entrada',
            'Combustible (%)',
            'Taller',
            'Motivo de ingreso',
            'Quién reporta',
            'Colaborador de UC',
            'Cargo del colaborador',
            'Nombre de quien entrega',
            'Cargo de quien entrega',
            'Identificación de quien entrega',
            'Teléfono de quien entrega',
            'Contacto del taller',
            'Estado del acta',
            'Evidencias generales',
            'Novedad',
            'Descripción de la novedad',
            'Categoría',
            'Lugar de intervención',
            'Sistemas que requieren intervención',
            'Qué se realizó',
            'Prioridad',
            'Responsable de la novedad',
            'Fecha de reporte de la novedad',
            'Fecha de solución de la novedad',
            'Sustitución de componentes (novedad)',
            'Detalle de sustitución (novedad)',
            'Ajustes o calibraciones (novedad)',
            'Detalle de ajustes o calibraciones (novedad)',
            'Prueba de funcionamiento (novedad)',
            'Detalle de prueba de funcionamiento (novedad)',
            'Evidencias de la novedad',
            'Firma y nombre de quien entrega',
            'Firma y nombre de quien recibe',
            'Fotografías generales',
            'Fotografías de la novedad',
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 14,
            'B' => 10,
            'C' => 12,
            'D' => 20,
            'E' => 22,
            'F' => 20,
            'G' => 18,
            'H' => 14,
            'I' => 22,
            'J' => 28,
            'K' => 22,
            'L' => 24,
            'M' => 22,
            'N' => 24,
            'O' => 22,
            'P' => 24,
            'Q' => 22,
            'R' => 24,
            'S' => 18,
            'T' => 48,
            'U' => 30,
            'V' => 40,
            'W' => 22,
            'X' => 24,
            'Y' => 40,
            'Z' => 36,
            'AA' => 14,
            'AB' => 22,
            'AC' => 22,
            'AD' => 22,
            'AE' => 30,
            'AF' => 22,
            'AG' => 36,
            'AH' => 24,
            'AI' => 36,
            'AJ' => 48,
            'AK' => 48,
            'AL' => 28,
            'AM' => 28,
            'AN' => 48,
            'AO' => 48,
        ];
    }

    /** @return Drawing[] */
    public function drawings(): array
    {
        $drawings = [];

        foreach ($this->signaturesByRow as $row => $signatures) {
            $this->agregarDibujo($drawings, $signatures['entrega'] ?? null, "AL{$row}", 'Firma de quien entrega', self::SIGNATURE_HEIGHT, 90);
            $this->agregarDibujo($drawings, $signatures['recibe'] ?? null, "AM{$row}", 'Firma de quien recibe', self::SIGNATURE_HEIGHT, 90);
        }

        foreach ($this->photosByRow as $row => $groups) {
            foreach (['generales' => 'AN', 'novedad' => 'AO'] as $group => $column) {
                foreach ($groups[$group] as $index => $evidencia) {
                    $this->agregarDibujo(
                        $drawings,
                        $evidencia->path,
                        "{$column}{$row}",
                        $evidencia->etiqueta ?: basename($evidencia->path),
                        self::PHOTO_HEIGHT,
                        self::PHOTO_WIDTH,
                        ($index % self::PHOTOS_PER_ROW) * (self::PHOTO_WIDTH + 5),
                        intdiv($index, self::PHOTOS_PER_ROW) * self::PHOTO_ROW_HEIGHT
                    );
                }
            }
        }

        return $drawings;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastRow = count($this->rows) + 1;

                foreach ($this->photosByRow as $row => $groups) {
                    $photoCount = max(count($groups['generales']), count($groups['novedad']));
                    $photoLines = (int) ceil($photoCount / self::PHOTOS_PER_ROW);
                    $hasSignature = ! empty($this->signaturesByRow[$row]['entrega'])
                        || ! empty($this->signaturesByRow[$row]['recibe']);

                    if ($photoLines > 0 || $hasSignature) {
                        $height = $photoLines * self::PHOTO_ROW_HEIGHT * 0.75;
                        $sheet->getRowDimension($row)->setRowHeight(max(
                            self::SIGNATURE_ROW_HEIGHT,
                            $height
                        ));
                    }
                }

                if ($lastRow >= 2) {
                    $sheet->getStyle("AL2:AM{$lastRow}")
                        ->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                        ->setVertical(Alignment::VERTICAL_BOTTOM)
                        ->setWrapText(true);
                }
            },
        ];
    }

    private function mapearFila(
        ActaTaller $acta,
        string $centro,
        ?ActaTallerNovedad $novedad,
        bool $incluirFirmas
    ): array
    {
        $colaborador = $acta->colaborador;
        $evidenciasActa = $acta->evidencias
            ->whereNull('novedad_id')
            ->map(fn ($evidencia) => $this->formatearEvidencia($evidencia))
            ->implode("\n");

        return [
            $acta->numero_acta,
            $centro,
            $acta->placa,
            $acta->fecha_entrega?->format('d/m/Y H:i'),
            $acta->fecha_estimada_solucion?->format('d/m/Y H:i'),
            $acta->fecha_cierre?->format('d/m/Y H:i'),
            $acta->kilometraje_entrada,
            $acta->combustible,
            $acta->taller,
            $acta->motivo_ingreso,
            $acta->quien_reporta,
            $colaborador ? trim("{$colaborador->nombres} {$colaborador->apellidos}") : null,
            $colaborador?->cargo,
            $acta->nombre_entrega,
            $acta->cargo_entrega,
            $acta->identificacion_entrega,
            $acta->telefono_entrega,
            $acta->contacto_taller,
            $acta->estado_label,
            $evidenciasActa,
            $novedad?->titulo,
            $novedad?->descripcion,
            $novedad?->categoria,
            $novedad?->lugar_intervencion,
            $novedad?->sistemas_requieren_intervencion,
            $novedad?->observacion_solucion,
            $novedad?->prioridad,
            $novedad?->responsable,
            $novedad?->fecha_reporte?->format('d/m/Y'),
            $novedad?->fecha_solucion?->format('d/m/Y'),
            $this->siNo($novedad?->sustitucion_componentes),
            $novedad?->sustitucion_componentes_detalle,
            $this->siNo($novedad?->ajustes_calibraciones),
            $novedad?->ajustes_calibraciones_detalle,
            $this->siNo($novedad?->prueba_funcionamiento),
            $novedad?->prueba_funcionamiento_detalle,
            $novedad?->evidencias
                ->map(fn ($evidencia) => $this->formatearEvidencia($evidencia))
                ->implode("\n"),
            $incluirFirmas ? $acta->nombre_entrega : null,
            $incluirFirmas ? $acta->nombre_recibe : null,
            null,
            null,
        ];
    }

    private function imagenes(Collection $evidencias): Collection
    {
        return $evidencias->filter(function (ActaTallerEvidencia $evidencia): bool {
            if (! Storage::disk('public')->exists($evidencia->path)) {
                return false;
            }

            $informacion = @getimagesize(Storage::disk('public')->path($evidencia->path));

            return $informacion !== false;
        })->values();
    }

    /** @param Drawing[] $drawings */
    private function agregarDibujo(
        array &$drawings,
        ?string $path,
        string $coordenada,
        string $nombre,
        int $alto,
        int $ancho,
        int $offsetX = 4,
        int $offsetY = 3
    ): void {
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return;
        }

        $rutaCompleta = Storage::disk('public')->path($path);
        $informacion = @getimagesize($rutaCompleta);
        if ($informacion === false) {
            return;
        }

        if ($informacion[2] === IMAGETYPE_WEBP) {
            $drawing = MemoryDrawing::fromString(Storage::disk('public')->get($path));
            $drawing
                ->setRenderingFunction(MemoryDrawing::RENDERING_PNG)
                ->setMimeType(MemoryDrawing::MIMETYPE_PNG);
        } else {
            $drawing = new Drawing();
            $drawing->setPath($rutaCompleta);
        }

        $drawing->setName($nombre);
        $drawing->setCoordinates($coordenada);
        $drawing->setOffsetX($offsetX);
        $drawing->setOffsetY($offsetY);
        $drawing->setResizeProportional(true);
        $drawing->setWidthAndHeight($ancho, $alto);

        $drawings[] = $drawing;
    }

    private function formatearEvidencia(ActaTallerEvidencia $evidencia): string
    {
        $nombre = $evidencia->etiqueta ?: basename($evidencia->path);

        return "{$nombre} | {$evidencia->url}";
    }

    private function siNo(?bool $valor): ?string
    {
        return $valor === null ? null : ($valor ? 'Sí' : 'No');
    }
}
