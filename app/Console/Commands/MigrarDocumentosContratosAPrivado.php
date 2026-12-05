<?php

namespace App\Console\Commands;

use App\Models\Gente\ContratoProrroga;
use App\Models\Gente\Preaviso;
use App\Models\Seguridad\Colaborador;
use App\Models\Seguridad\ColaboradorDocumento;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Illuminate\Console\Command;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class MigrarDocumentosContratosAPrivado extends Command
{
    protected $signature = 'gente:migrar-documentos-contratos-privados
                            {--dry-run : Lista los archivos sin copiarlos ni eliminarlos}';

    protected $description = 'Migra documentos contractuales del disco público al privado sin eliminar archivos no verificados.';

    public function handle(): int
    {
        $publico = Storage::disk('public');
        $privado = Storage::disk('private');
        $errores = [];
        $migrados = 0;
        $yaMigrados = 0;

        foreach ($this->rutas() as $ruta) {
            if (! $this->rutaValida($ruta)) {
                $errores[] = "{$ruta}: ruta no permitida.";
                continue;
            }

            if (! $publico->exists($ruta)) {
                if ($privado->exists($ruta)) {
                    $yaMigrados++;
                    continue;
                }

                $errores[] = "{$ruta}: no existe en ninguno de los discos.";
                continue;
            }

            if ($this->referenciadaPorOtroDocumento($ruta)) {
                $errores[] = "{$ruta}: también la usa un documento ajeno al módulo de contratos.";
                continue;
            }

            if ($this->option('dry-run')) {
                $this->line("Se migraría: {$ruta}");
                continue;
            }

            $checksumPublico = $this->checksum($publico, $ruta);
            if ($checksumPublico === null) {
                $errores[] = "{$ruta}: no se pudo leer el archivo de origen.";
                continue;
            }

            if ($privado->exists($ruta)) {
                if (! hash_equals($checksumPublico, $this->checksum($privado, $ruta) ?? '')) {
                    $errores[] = "{$ruta}: el archivo privado existente no coincide; no se eliminó el origen.";
                    continue;
                }
            } else {
                $stream = $publico->readStream($ruta);
                if (! is_resource($stream)) {
                    $errores[] = "{$ruta}: no se pudo abrir el archivo de origen.";
                    continue;
                }

                try {
                    $privado->writeStream($ruta, $stream);
                } finally {
                    fclose($stream);
                }

                if (! hash_equals($checksumPublico, $this->checksum($privado, $ruta) ?? '')) {
                    $errores[] = "{$ruta}: la copia no pasó la verificación; se conservó el origen.";
                    continue;
                }
            }

            if (! $publico->delete($ruta)) {
                $errores[] = "{$ruta}: la copia es válida, pero no se pudo retirar el origen público.";
                continue;
            }

            $migrados++;
        }

        if ($errores !== []) {
            $this->error(implode(PHP_EOL, $errores));

            return self::FAILURE;
        }

        $this->info("Migrados: {$migrados}; ya estaban en privado: {$yaMigrados}.");

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function rutas(): array
    {
        $consultas = [
            ColaboradorDocumento::withTrashed()
                ->whereIn('campo', ColaboradorDocumentoCampos::contractuales())
                ->whereNotNull('path')
                ->pluck('path'),
            ContratoProrroga::withTrashed()->whereNotNull('documento_path')->pluck('documento_path'),
            Preaviso::withTrashed()->whereNotNull('documento_path')->pluck('documento_path'),
        ];

        if (Schema::hasColumn((new Colaborador)->getTable(), 'documento_contrato')) {
            $consultas[] = Colaborador::withTrashed()->whereNotNull('documento_contrato')->pluck('documento_contrato');
        }

        return collect($consultas)->flatten()->filter()->unique()->values()->all();
    }

    private function rutaValida(string $ruta): bool
    {
        return str_starts_with($ruta, 'colaboradores/')
            && ! str_contains($ruta, '..')
            && ! str_contains($ruta, '\\');
    }

    private function referenciadaPorOtroDocumento(string $ruta): bool
    {
        return ColaboradorDocumento::withTrashed()
            ->where('path', $ruta)
            ->whereNotIn('campo', ColaboradorDocumentoCampos::contractuales())
            ->exists();
    }

    private function checksum(FilesystemAdapter $disco, string $ruta): ?string
    {
        $stream = $disco->readStream($ruta);
        if (! is_resource($stream)) {
            return null;
        }

        $contexto = hash_init('sha256');
        hash_update_stream($contexto, $stream);
        fclose($stream);

        return hash_final($contexto);
    }
}
