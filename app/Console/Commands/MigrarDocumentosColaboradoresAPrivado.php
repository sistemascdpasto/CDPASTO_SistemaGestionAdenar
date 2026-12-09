<?php

namespace App\Console\Commands;

use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Termina la transición al almacenamiento unificado en colaborador_documentos / disco private.
 *
 * Lo que hace, en orden:
 *
 *   PASO 1 — Backfill de columnas legacy a colaborador_documentos
 *     Para cada colaborador que tenga un valor en alguna de las 8 columnas
 *     directas (documento_cedula, documento_licencia_conduccion, etc.) y NO
 *     tenga ya un registro en colaborador_documentos para ese campo:
 *       · Crea el registro en colaborador_documentos.
 *       · Mueve el archivo de public → private (con verificación SHA-256).
 *       · Pone la columna en NULL en colaboradores.
 *     Si ya existe un registro en colaborador_documentos, solo pone la columna
 *     en NULL (el archivo ya fue migrado o subido por el nuevo flujo).
 *
 *   PASO 2 — Registros en colaborador_documentos que aún tengan su archivo en public
 *     Para registros no-contractuales cuyos archivos aún estén en public
 *     (subidos antes del cambio de disco): los mueve a private.
 *
 * SOLO para producción. Usar --force para correr en otro entorno.
 *
 * Uso:
 *   php artisan gente:migrar-documentos-colaboradores-privados
 *   php artisan gente:migrar-documentos-colaboradores-privados --dry-run
 *   php artisan gente:migrar-documentos-colaboradores-privados --force
 */
class MigrarDocumentosColaboradoresAPrivado extends Command
{
    protected $signature = 'gente:migrar-documentos-colaboradores-privados
                            {--dry-run : Lista los cambios sin ejecutarlos}
                            {--force  : Permite ejecutar fuera de producción}';

    protected $description = 'Backfill de columnas legacy → colaborador_documentos y migración de archivos public → private.';

    /** Columnas directas legacy en la tabla colaboradores. */
    private const COLUMNAS_LEGACY = [
        'documento_cedula',
        'documento_licencia_conduccion',
        'documento_carnet_manejo_defensivo',
        'documento_certificado_manejo_defensivo',
        'documento_carnet_ingreso_cd',
        'documento_simit',
        'documento_examen_medico_ocupacional',
        'documento_recordatorio_vehiculo_licencia_conduccion',
    ];

    public function handle(): int
    {
        if (! app()->environment('production') && ! $this->option('force')) {
            $this->error('Este comando solo corre en producción. Usa --force para ejecutarlo en otro entorno.');
            return self::FAILURE;
        }

        $dryRun  = (bool) $this->option('dry-run');
        $publico = Storage::disk('public');
        $privado = Storage::disk('private');

        $errores      = [];
        $backfills    = 0;
        $soloNull     = 0;
        $movidos      = 0;
        $yaMigrados   = 0;

        // ══════════════════════════════════════════════════════════════════
        // PASO 1: Columnas legacy → colaborador_documentos + public → private
        // ══════════════════════════════════════════════════════════════════
        $this->info('PASO 1 — Backfill de columnas legacy...');

        Colaborador::withTrashed()
            ->select(['id', 'created_at', ...self::COLUMNAS_LEGACY])
            ->each(function (Colaborador $colaborador) use (
                $publico, $privado, $dryRun,
                &$backfills, &$soloNull, &$movidos, &$yaMigrados, &$errores,
            ): void {
                foreach (self::COLUMNAS_LEGACY as $campo) {
                    $rutaLegacy = $colaborador->getAttribute($campo);
                    if (! is_string($rutaLegacy) || $rutaLegacy === '') {
                        continue;
                    }

                    // ¿Ya tiene registro en colaborador_documentos para este campo?
                    $yaEnTabla = ColaboradorDocumento::withTrashed()
                        ->where('colaborador_id', $colaborador->id)
                        ->where('campo', $campo)
                        ->exists();

                    if (! $yaEnTabla) {
                        // Mover archivo public → private (si está en public).
                        $rutaDestino = $this->resolverRutaDestino($rutaLegacy, $publico, $privado);

                        if (! $dryRun) {
                            if ($publico->exists($rutaLegacy)) {
                                $resultado = $this->moverArchivo($publico, $privado, $rutaLegacy);
                                if ($resultado !== 'ok' && $resultado !== 'ya_en_private') {
                                    $errores[] = $resultado;
                                    return;
                                }
                            }

                            // Crear registro en colaborador_documentos.
                            ColaboradorDocumento::create([
                                'colaborador_id'  => $colaborador->id,
                                'campo'           => $campo,
                                'path'            => $rutaDestino,
                                'nombre_original' => basename($rutaLegacy),
                                'fecha_documento' => Carbon::parse($colaborador->created_at)->toDateString(),
                            ]);

                            // Limpiar columna legacy.
                            DB::table('colaboradores')
                                ->where('id', $colaborador->id)
                                ->update([$campo => null]);
                        }

                        $backfills++;
                        $this->line("  ✓ [backfill] colaborador #{$colaborador->id} {$campo} → {$rutaDestino}");
                    } else {
                        // Ya tiene registro en tabla — solo limpiar la columna.
                        if (! $dryRun) {
                            DB::table('colaboradores')
                                ->where('id', $colaborador->id)
                                ->whereNotNull($campo)
                                ->update([$campo => null]);
                        }

                        $soloNull++;
                        $this->line("  → [null] colaborador #{$colaborador->id} {$campo} (ya en tabla)");
                    }
                }
            });

        // ══════════════════════════════════════════════════════════════════
        // PASO 2: Archivos en colaborador_documentos que aún estén en public
        // ══════════════════════════════════════════════════════════════════
        $this->info('PASO 2 — Moviendo archivos restantes de public → private...');

        $contractuales = ColaboradorDocumentoCampos::contractuales();

        ColaboradorDocumento::withTrashed()
            ->whereNotIn('campo', $contractuales)
            ->whereNotNull('path')
            ->each(function (ColaboradorDocumento $doc) use (
                $publico, $privado, $dryRun,
                &$movidos, &$yaMigrados, &$errores,
            ): void {
                $ruta = $doc->path;
                if (! is_string($ruta) || $ruta === '') {
                    return;
                }

                if (! $publico->exists($ruta)) {
                    // Ya está en private o no existe — no hacer nada.
                    if ($privado->exists($ruta)) {
                        $yaMigrados++;
                    }
                    return;
                }

                if ($dryRun) {
                    $this->line("  → Se movería: doc #{$doc->id} {$ruta}");
                    $movidos++;
                    return;
                }

                $resultado = $this->moverArchivo($publico, $privado, $ruta);
                if ($resultado === 'ok') {
                    $movidos++;
                    $this->line("  ✓ [movido] doc #{$doc->id} {$ruta}");
                } elseif ($resultado === 'ya_en_private') {
                    $yaMigrados++;
                } else {
                    $errores[] = $resultado;
                }
            });

        // ══════════════════════════════════════════════════════════════════
        // Resultado
        // ══════════════════════════════════════════════════════════════════
        if ($errores !== []) {
            $this->error(implode(PHP_EOL, $errores));
        }

        $prefijo = $dryRun ? '[dry-run] ' : '';
        $this->info("{$prefijo}Backfills: {$backfills} | Solo NULL: {$soloNull} | Archivos movidos: {$movidos} | Ya en private: {$yaMigrados} | Errores: " . count($errores));

        return $errores === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Mueve un archivo de public a private con verificación de integridad.
     *
     * @return 'ok'|'ya_en_private'|string   string = mensaje de error
     */
    private function moverArchivo(FilesystemAdapter $publico, FilesystemAdapter $privado, string $ruta): string
    {
        $checksumOrigen = $this->checksum($publico, $ruta);
        if ($checksumOrigen === null) {
            return "{$ruta}: no se pudo leer el archivo de origen.";
        }

        if ($privado->exists($ruta)) {
            // Ya existe en private — verificar que coincida.
            $checksumDestino = $this->checksum($privado, $ruta);
            if (! hash_equals($checksumOrigen, $checksumDestino ?? '')) {
                return "{$ruta}: ya existe en private pero no coincide; se conservó el origen.";
            }
            $publico->delete($ruta);
            return 'ya_en_private';
        }

        $stream = $publico->readStream($ruta);
        if (! is_resource($stream)) {
            return "{$ruta}: no se pudo abrir el stream de origen.";
        }

        try {
            $privado->writeStream($ruta, $stream);
        } finally {
            fclose($stream);
        }

        if (! hash_equals($checksumOrigen, $this->checksum($privado, $ruta) ?? '')) {
            $privado->delete($ruta);
            return "{$ruta}: la copia no pasó la verificación; se conservó el origen.";
        }

        $publico->delete($ruta);
        return 'ok';
    }

    /**
     * El path que tendrá el archivo en private: si ya está en private se usa
     * tal cual; si está en public se usa la misma ruta relativa.
     */
    private function resolverRutaDestino(string $rutaLegacy, FilesystemAdapter $publico, FilesystemAdapter $privado): string
    {
        return $rutaLegacy; // La ruta relativa es la misma en ambos discos.
    }

    private function checksum(FilesystemAdapter $disco, string $ruta): ?string
    {
        $stream = $disco->readStream($ruta);
        if (! is_resource($stream)) {
            return null;
        }
        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $stream);
        fclose($stream);
        return hash_final($ctx);
    }
}
