<?php

namespace App\Exports\Flota;

use App\Models\Flota\ActaTaller;
use App\Models\Flota\ActaTallerEvidencia;
use App\Models\Flota\ActaTallerNovedad;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;

class ActaTallerCompletaExport implements FromArray, WithColumnWidths, WithHeadings
{
    private array $rows;

    public function __construct(ActaTaller $acta, string $centro)
    {
        $novedades = $acta->novedades;
        $filasNovedades = $novedades->isEmpty() ? [null] : $novedades;

        $this->rows = collect($filasNovedades)
            ->map(fn (?ActaTallerNovedad $novedad) => $this->mapearFila($acta, $centro, $novedad))
            ->all();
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
        ];
    }

    private function mapearFila(ActaTaller $acta, string $centro, ?ActaTallerNovedad $novedad): array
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
        ];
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
