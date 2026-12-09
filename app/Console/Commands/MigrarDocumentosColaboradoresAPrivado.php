<?php

namespace App\Console\Commands;

use App\Models\Seguridad\ColaboradorDocumento;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Traslada los documentos generales (no contractuales) del disco public
 * al disco private, referenciados en colaborador_documentos.
 *
 *   · Omite el backfill de columnas legacy (ya no existen).
 *   · Excluye los documentos contractuales (documento_contrato,
 *     documento_prorroga, documento_preaviso_terminacion) — ya migrados
 *     por el comando anterior.
 *   · Verifica cada copia con checksum SHA-256 antes de borrar el origen.
 *   · Es idempotente: puede ejecutarse varias veces sin duplicar archivos;
 *     los que ya están en private se detectan y solo se limpia el origen
 *     público si el checksum coincide.
 *
 * Uso:
 *   php artisan gente:migrar-documentos-colaboradores-privados
 *   php artisan gente:migrar-documentos-colaboradores-privados --dry-run
 */
class MigrarDocumentosColaboradoresAPrivado extends Command
{
    protected $signature = 'gente:migrar-documentos-colaboradores-privados
                            {--dry-run : Lista los archivos que se moverían sin moverlos}';

    protected $description = 'Traslada documentos generales (no contractuales) de colaboradores del disco public al private con verificación de checksum.';

    public function handle(): int
    {
        $dryRun  = (bool) $this->option('dry-run');
        $publico = Storage::disk('public');
        $privado = Storage::disk('private');

        $errores    = [];
        $movidos    = 0;
        $yaPrivate  = 0;
        $sinOrigen  = 0;
        $procesados = 0;

        // Solo documentos NO contractuales. Los contractuales ya fueron
        // migrados por gente:migrar-documentos-contratos-privados.
        $contractuales = ColaboradorDocumentoCampos::contractuales();

        ColaboradorDocumento::withTrashed()
            ->whereNotIn('campo', $contractuales)
            ->whereNotNull('path')
            ->where('path', '!=', '')
            ->orderBy('id')
            ->chunk(500, function ($documentos) use (
                $publico, $privado, $dryRun,
                &$errores, &$movidos, &$yaPrivate, &$sinOrigen, &$procesados,
            ): void {
                foreach ($documentos as $documento) {
                    $procesados++;
                    $ruta = $documento->path;

                    // Rutas inválidas: ignorar.
                    if (str_contains($ruta, '..') || str_contains($ruta, '\\')) {
                        $errores[] = "doc #{$documento->id}: ruta inválida ({$ruta}).";
                        continue;
                    }

                    $existePublico = $publico->exists($ruta);
                    $existePrivado = $privado->exists($ruta);

                    if (! $existePublico) {
                        if ($existePrivado) {
                            $yaPrivate++;
                        } else {
                            $sinOrigen++;
                            $this->warn("  doc #{$documento->id} ({$documento->campo}): sin archivo en ningún disco — {$ruta}");
                        }
                        continue;
                    }

                    if ($existePrivado) {
                        // Ambos discos: verificar checksum y limpiar el público.
                        $checksumPublico = $this->checksum($publico, $ruta);
                        $checksumPrivado = $this->checksum($privado, $ruta);

                        if ($checksumPublico !== null
                            && $checksumPrivado !== null
                            && hash_equals($checksumPublico, $checksumPrivado)) {
                            if (! $dryRun) {
                                $publico->delete($ruta);
                            }
                            $yaPrivate++;
                            $this->line("  = [ya en private] doc #{$documento->id} — origen público retirado");
                        } else {
                            $errores[] = "doc #{$documento->id}: conflicto — el archivo existe en ambos discos pero no coinciden ({$ruta}).";
                        }
                        continue;
                    }

                    if ($dryRun) {
                        $this->line("  → Se movería: doc #{$documento->id} ({$documento->campo}) {$ruta}");
                        $movidos++;
                        continue;
                    }

                    $resultado = $this->moverConVerificacion($publico, $privado, $ruta);

                    if ($resultado === 'ok') {
                        $movidos++;
                        $this->line("  ✓ doc #{$documento->id} ({$documento->campo}) → private");
                    } else {
                        $errores[] = "doc #{$documento->id}: {$resultado}";
                    }
                }
            });

        // ── Resultado ─────────────────────────────────────────────────────
        if ($errores !== []) {
            $this->error(implode(PHP_EOL, $errores));
        }

        $prefijo = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefijo}Revisados: {$procesados} | Movidos: {$movidos} | Ya en private: {$yaPrivate} | Sin archivo: {$sinOrigen} | Errores: " . count($errores));

        return $errores === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Copia el archivo a private, verifica el checksum SHA-256 y solo
     * entonces borra el origen público. Si la verificación falla, revierte
     * la copia y conserva el origen.
     *
     * @return 'ok'|string  string = mensaje de error
     */
    private function moverConVerificacion(FilesystemAdapter $publico, FilesystemAdapter $privado, string $ruta): string
    {
        $checksumOrigen = $this->checksum($publico, $ruta);
        if ($checksumOrigen === null) {
            return "no se pudo leer el origen ({$ruta}).";
        }

        $stream = $publico->readStream($ruta);
        if (! is_resource($stream)) {
            return "no se pudo abrir el stream de origen ({$ruta}).";
        }

        try {
            $privado->writeStream($ruta, $stream);
        } catch (\Throwable $e) {
            return "no se pudo escribir en private ({$ruta}): {$e->getMessage()}";
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $checksumDestino = $this->checksum($privado, $ruta);
        if ($checksumDestino === null || ! hash_equals($checksumOrigen, $checksumDestino)) {
            $privado->delete($ruta);
            return "la copia no pasó la verificación de checksum; origen conservado ({$ruta}).";
        }

        if (! $publico->delete($ruta)) {
            return "copiado y verificado, pero no se pudo retirar el origen público ({$ruta}).";
        }

        return 'ok';
    }

    private function checksum(FilesystemAdapter $disco, string $ruta): ?string
    {
        try {
            $stream = $disco->readStream($ruta);
        } catch (\Throwable) {
            return null;
        }

        if (! is_resource($stream)) {
            return null;
        }

        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $stream);
        fclose($stream);

        return hash_final($ctx);
    }
}
