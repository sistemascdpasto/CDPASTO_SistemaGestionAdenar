<?php

namespace App\Console\Commands;

use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saneamiento para Railway (producción): detecta colaboradores que fueron
 * desactivados manualmente (is_active = false) pero cuyo contrato quedó en
 * estado='activo' sin ninguna prórroga de tipo 'finalizacion'.
 *
 * Para cada uno:
 *   1. Determina la fecha de finalización:
 *      a) La fecha del último registro de desactivación en el historial, o
 *      b) La fecha_fin del propio contrato si existe y no es futura, o
 *      c) La fecha de updated_at del colaborador (cuando fue modificado), o
 *      d) Hoy como último recurso.
 *   2. Marca el contrato como 'finalizado' y guarda fecha_finalizacion.
 *   3. Crea el registro en contrato_prorrogas con tipo='finalizacion'.
 *   4. Registra en colaborador_activacion_historial si aún no existe el
 *      registro de desactivación.
 *
 * SOLO para producción: el comando aborta si APP_ENV no es 'production'.
 * En local usa --force para saltarse esa guarda.
 *
 * Uso:
 *   php artisan gente:sanar-contratos-inactivos
 *   php artisan gente:sanar-contratos-inactivos --dry-run
 *   php artisan gente:sanar-contratos-inactivos --force   (omite guarda de entorno)
 */
class SanarContratosInactivosProduccion extends Command
{
    protected $signature = 'gente:sanar-contratos-inactivos
                            {--dry-run : Muestra los afectados sin modificar nada}
                            {--force  : Permite ejecutar fuera de producción}';

    protected $description = 'Finaliza formalmente los contratos activos de colaboradores desactivados manualmente (solo producción).';

    public function handle(): int
    {
        $esProduccion = app()->environment('production');

        if (! $esProduccion && ! $this->option('force')) {
            $this->error('Este comando solo corre en producción. Usa --force para ejecutarlo en otro entorno.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        // Usuario administrador que figurará como registrador de las finalizaciones.
        $admin = User::role('Administrador')->orderBy('id')->first();
        if (! $admin) {
            $this->error('No se encontró ningún usuario con rol Administrador. Abortando.');
            return self::FAILURE;
        }

        // Colaboradores inactivos con al menos un contrato en estado='activo' y sin
        // ninguna prórroga de tipo 'finalizacion'.
        $colaboradores = Colaborador::query()
            ->where('is_active', false)
            ->whereHas('contratos', fn ($q) => $q->where('estado', 'activo'))
            ->whereDoesntHave('prorrogas', fn ($q) => $q->where('tipo', 'finalizacion'))
            ->with([
                'contratos'  => fn ($q) => $q->where('estado', 'activo')->orderByDesc('fecha_inicio')->orderByDesc('id'),
                'activacionHistorial' => fn ($q) => $q->where('is_active', false)->orderByDesc('fecha')->limit(1),
            ])
            ->get();

        if ($colaboradores->isEmpty()) {
            $this->info('No hay colaboradores que necesiten saneamiento. Todo está en orden.');
            return self::SUCCESS;
        }

        $this->info("Colaboradores a sanear: {$colaboradores->count()}");

        $filas = [];
        foreach ($colaboradores as $colaborador) {
            $contrato = $colaborador->contratos->first();
            if (! $contrato) {
                continue;
            }

            $fechaFinalizacion = $this->resolverFechaFinalizacion($colaborador, $contrato);
            $fuente            = $this->fuenteFecha($colaborador, $contrato);

            $filas[] = [
                $colaborador->id,
                "{$colaborador->nombres} {$colaborador->apellidos}",
                $colaborador->cedula ?? '—',
                $fechaFinalizacion->toDateString(),
                $fuente,
            ];

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($colaborador, $contrato, $fechaFinalizacion, $admin): void {
                // 1. Marcar contrato como finalizado.
                $contrato->update([
                    'estado'            => 'finalizado',
                    'fecha_finalizacion' => $fechaFinalizacion->toDateString(),
                ]);

                // 2. Crear prórroga de finalización.
                $colaborador->prorrogas()->create([
                    'contrato_id'    => $contrato->id,
                    'registrado_por' => $admin->id,
                    'fecha_anterior' => $contrato->fecha_fin?->toDateString() ?? $fechaFinalizacion->toDateString(),
                    'fecha_nueva'    => $fechaFinalizacion->toDateString(),
                    'tipo'           => 'finalizacion',
                    'observaciones'  => 'Saneamiento automático: contrato finalizado al detectar colaborador inactivo sin finalización formal.',
                ]);

                // 3. Asegurar que haya registro en historial de activaciones.
                $yaExiste = $colaborador->activacionHistorial()
                    ->where('is_active', false)
                    ->where('tipo', 'finalizacion_contrato')
                    ->exists();

                if (! $yaExiste) {
                    $colaborador->activacionHistorial()->create([
                        'is_active'     => false,
                        'tipo'          => 'finalizacion_contrato',
                        'fecha'         => $fechaFinalizacion,
                        'motivo'        => 'Saneamiento automático',
                        'observaciones' => 'Registrado por el comando gente:sanar-contratos-inactivos.',
                        'user_id'       => $admin->id,
                    ]);
                }
            });
        }

        $this->table(
            ['ID', 'Colaborador', 'Cédula', 'Fecha finalización', 'Fuente fecha'],
            $filas,
        );

        if ($dryRun) {
            $this->warn('Modo --dry-run: no se realizaron cambios.');
        } else {
            $this->info("Saneamiento completado: {$colaboradores->count()} contratos finalizados.");
        }

        return self::SUCCESS;
    }

    /**
     * Determina la mejor fecha de finalización disponible para el colaborador.
     * Prioridad: historial de desactivación → fecha_fin del contrato (si no es futura)
     * → updated_at del colaborador → hoy.
     */
    private function resolverFechaFinalizacion(Colaborador $colaborador, $contrato): Carbon
    {
        $hoy = Carbon::today();

        // a) Fecha del último evento de desactivación en el historial.
        $ultimaDesactivacion = $colaborador->activacionHistorial->first();
        if ($ultimaDesactivacion?->fecha) {
            $fecha = Carbon::parse($ultimaDesactivacion->fecha)->startOfDay();
            if (! $fecha->isFuture()) {
                return $fecha;
            }
        }

        // b) fecha_fin del contrato, si existe y no es futura.
        if ($contrato->fecha_fin) {
            $fechaFin = Carbon::parse($contrato->fecha_fin)->startOfDay();
            if (! $fechaFin->isFuture()) {
                return $fechaFin;
            }
        }

        // c) updated_at del colaborador (aproximación de cuándo fue editado).
        if ($colaborador->updated_at) {
            $actualizado = Carbon::parse($colaborador->updated_at)->startOfDay();
            if (! $actualizado->isFuture()) {
                return $actualizado;
            }
        }

        // d) Hoy como último recurso.
        return $hoy;
    }

    /**
     * Texto descriptivo de la fuente usada para la fecha (para la tabla de salida).
     */
    private function fuenteFecha(Colaborador $colaborador, $contrato): string
    {
        $hoy = Carbon::today();

        $ultimaDesactivacion = $colaborador->activacionHistorial->first();
        if ($ultimaDesactivacion?->fecha) {
            $fecha = Carbon::parse($ultimaDesactivacion->fecha)->startOfDay();
            if (! $fecha->isFuture()) {
                return 'historial desactivación';
            }
        }

        if ($contrato->fecha_fin) {
            $fechaFin = Carbon::parse($contrato->fecha_fin)->startOfDay();
            if (! $fechaFin->isFuture()) {
                return 'fecha_fin contrato';
            }
        }

        if ($colaborador->updated_at) {
            $actualizado = Carbon::parse($colaborador->updated_at)->startOfDay();
            if (! $actualizado->isFuture()) {
                return 'updated_at colaborador';
            }
        }

        return 'hoy (fallback)';
    }
}
