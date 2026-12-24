<?php

namespace App\Services\Gente;

use App\Models\Gente\Cargo;
use App\Models\Gente\ColaboradorCalificacion;
use App\Models\Seguridad\Colaborador;
use App\Support\HojaCalculo;
use Illuminate\Support\Facades\Log;
use Throwable;

class ColaboradorCalificacionImportService
{
    private const HEADER_MAP = [
        'COLABORADOR' => 'colaborador',
        'NOTAMODULO' => 'nota_modulo',
        'NOTA' => 'nota_modulo',
        'MODULO' => 'modulo',
        'IDENTIFICACION' => 'identificacion',
        'IDENTIFICAC' => 'identificacion',
        'CEDULA' => 'identificacion',
        'CENTRODISTRIBUCION' => 'centro_distribucion',
        'CENTRO' => 'centro_distribucion',
        'CARGO' => 'cargo',
        'ID' => 'modulo_id_externo',
    ];

    public function importar(string $rutaArchivo, int $mes, int $anio): array
    {
        $spreadsheet = HojaCalculo::cargar($rutaArchivo);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = HojaCalculo::filas($worksheet, true, true);

        if (empty($rows)) {
            return ['procesados' => 0, 'creados' => 0, 'actualizados' => 0, 'no_encontrados' => 0, 'errores' => 0];
        }

        // 1. Mapear encabezados
        $headerRow = array_shift($rows);
        $columnaAMapa = [];

        foreach ($headerRow as $letra => $textoHeader) {
            $norm = $this->normalizar((string) $textoHeader);
            
            // Coincidencia exacta primero
            $encontrado = false;
            foreach (self::HEADER_MAP as $clave => $campo) {
                if ($norm === $clave) {
                    $columnaAMapa[$letra] = $campo;
                    $encontrado = true;
                    break;
                }
            }

            // Coincidencia por subcadena si no hubo exacta
            if (!$encontrado) {
                foreach (self::HEADER_MAP as $clave => $campo) {
                    if (str_contains($norm, $clave)) {
                        $columnaAMapa[$letra] = $campo;
                        break;
                    }
                }
            }
        }

        $procesados = 0;
        $creados = 0;
        $actualizados = 0;
        $noEncontrados = 0;
        $errores = 0;

        $colaboradoresPorIdentificacion = [];
        foreach (Colaborador::query()->whereNotNull('cedula')->get(['id', 'cedula', 'nombres', 'apellidos']) as $colaborador) {
            $identificacionNormalizada = $this->normalizar((string) $colaborador->cedula);
            if ($identificacionNormalizada !== '') {
                $colaboradoresPorIdentificacion[$identificacionNormalizada] = $colaborador;
            }
        }

        foreach ($rows as $numeroFila => $fila) {
            $datosRow = [];

            foreach ($columnaAMapa as $letra => $campo) {
                $valor = trim((string) ($fila[$letra] ?? ''));
                $datosRow[$campo] = $valor;
            }

            $identificacion = trim((string) ($datosRow['identificacion'] ?? ''));
            $modulo = trim((string) ($datosRow['modulo'] ?? ''));

            if ($modulo === '') {
                continue;
            }

            try {
                $procesados++;

                $normIdentificacion = $identificacion !== '' ? $this->normalizar($identificacion) : '';
                $colaboradorMatch = $normIdentificacion !== ''
                    ? ($colaboradoresPorIdentificacion[$normIdentificacion] ?? null)
                    : null;

                if ($colaboradorMatch === null) {
                    $noEncontrados++;
                    continue;
                }

                $identificacion = (string) $colaboradorMatch->cedula;
                if (empty($datosRow['colaborador'])) {
                    $datosRow['colaborador'] = trim("{$colaboradorMatch->nombres} {$colaboradorMatch->apellidos}");
                }

                $notaRaw = $datosRow['nota_modulo'] ?? null;
                $notaFloat = null;
                if ($notaRaw !== null && $notaRaw !== '') {
                    $notaClean = str_replace(',', '.', (string) $notaRaw);
                    $notaFloat = is_numeric($notaClean) ? round((float) $notaClean, 2) : null;
                }

                $record = ColaboradorCalificacion::updateOrCreate(
                    [
                        'identificacion' => $identificacion,
                        'modulo' => $modulo,
                        'mes' => $mes,
                        'anio' => $anio,
                    ],
                    [
                        'colaborador_id' => $colaboradorMatch->id,
                        'colaborador' => $datosRow['colaborador'] ?? null,
                        'cargo' => Cargo::nombreCanonico($datosRow['cargo'] ?? null),
                        'centro_distribucion' => $datosRow['centro_distribucion'] ?? null,
                        'modulo_id_externo' => $datosRow['modulo_id_externo'] ?? null,
                        'nota_modulo' => $notaFloat,
                    ]
                );

                if ($record->wasRecentlyCreated) {
                    $creados++;
                } else {
                    $actualizados++;
                }
            } catch (Throwable $e) {
                Log::warning("Importación Calificaciones: error en fila {$numeroFila}: {$e->getMessage()}");
                $errores++;
            }
        }

        return [
            'procesados' => $procesados,
            'creados' => $creados,
            'actualizados' => $actualizados,
            'no_encontrados' => $noEncontrados,
            'errores' => $errores,
        ];
    }

    private function normalizar(string $texto): string
    {
        $str = mb_strtoupper(trim($texto), 'UTF-8');
        $str = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú', 'Ü', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'U', 'N'], $str);
        return preg_replace('/[^A-Z0-9]/', '', $str) ?? $str;
    }
}
