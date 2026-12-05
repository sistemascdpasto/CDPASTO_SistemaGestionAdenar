<?php

namespace App\Services\Gente;

use App\Models\Seguridad\Colaborador;
use App\Services\Seguridad\CargoHistorialService;
use App\Support\Gente\ColaboradorPaso3Policy;
use App\Support\Seguridad\ColaboradorDocumentoCampos;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ActualizarColaboradorPaso3Service
{
    private const CAMPOS_NUEVO_CONTRATO = ['tipo_contrato', 'tipo_contrato_otro', 'fecha_inicio', 'fecha_fin', 'cargo', 'area'];

    private const CAMPOS_CARGO = ['cargo', 'cargo_fecha_inicio', 'perfil_nombre', 'perfil'];

    public function __construct(
        private readonly CargoHistorialService $cargoHistorial,
        private readonly ContratoVigenciaService $contratoVigencia,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Datos validados y normalizados del paso 3
     */
    public function ejecutar(
        Colaborador $colaborador,
        array $data,
        bool $estadoSolicitado,
        ?int $registradoPor,
    ): ?string {
        return DB::transaction(function () use ($colaborador, $data, $estadoSolicitado, $registradoPor): ?string {
            $colaborador = Colaborador::query()->lockForUpdate()->findOrFail($colaborador->getKey());
            $cambioEstado = ColaboradorPaso3Policy::cambiaEstado($colaborador, $estadoSolicitado);
            $fechaFinalizacion = $data['fecha_finalizacion'] ?? null;
            $primerContrato = $colaborador->contratos()->reorder()->orderBy('fecha_inicio')->orderBy('id')->first();

            [
                'data' => $data,
                'principal' => $principal,
                'baseContrato' => $baseContrato,
                'solicitaDatosContrato' => $solicitaDatosContrato,
                'datosNuevoContrato' => $datosNuevoContrato,
                'contratosEditados' => $contratosEditados,
                'cargosEditados' => $cargosEditados,
                'registrarCargoInicial' => $registrarCargoInicial,
                'forzarNuevoCargo' => $forzarNuevoCargo,
                'solicitaNuevoContrato' => $solicitaNuevoContrato,
                'cargo' => $cargo,
                'cargoFechaInicio' => $cargoFechaInicio,
                'cargoPerfilNombre' => $cargoPerfilNombre,
                'cargoPerfil' => $cargoPerfil,
            ] = $this->prepararDatos($colaborador, $data, $primerContrato);

            if (! $colaborador->contratos()->exists()
                && empty($baseContrato['fecha_inicio'])
                && $solicitaDatosContrato) {
                throw ValidationException::withMessages([
                    'fecha_ingreso_empresa' => 'Registre la fecha de inicio para guardar los datos del contrato.',
                ]);
            }

            $colaborador->update([...$data, 'wizard_step' => max((int) $colaborador->wizard_step, 3)]);

            $base = $baseContrato;
            $esNuevoContrato = ColaboradorPaso3Policy::debeCrearContrato(
                $colaborador->fresh(),
                $solicitaNuevoContrato,
                $cambioEstado,
                $estadoSolicitado,
            );

            $this->aplicarContratosEditados($colaborador, $contratosEditados);
            $this->aplicarCargosEditados($colaborador, $cargosEditados);

            if ($cambioEstado && ! $estadoSolicitado) {
                $contratoActual = $this->contratoVigencia->contratoActual($colaborador);
                if (! $contratoActual) {
                    throw ValidationException::withMessages([
                        'fecha_ingreso_empresa' => 'Debe existir un contrato activo para registrar su finalización.',
                    ]);
                }

                $this->contratoVigencia->finalizarContrato(
                    $colaborador,
                    $contratoActual,
                    $fechaFinalizacion,
                    $data['motivo_retiro'] ?? null,
                    $registradoPor,
                );
            } elseif ($esNuevoContrato) {
                $this->crearContratoNuevo(
                    $colaborador,
                    $datosNuevoContrato,
                    $base,
                    ['cargo' => $cargo, 'fecha_inicio' => $cargoFechaInicio, 'perfil_nombre' => $cargoPerfilNombre, 'perfil' => $cargoPerfil],
                    $data['area'] ?? null,
                    $cambioEstado,
                    $registradoPor,
                );
            } elseif ($base['tipo_contrato'] || $cambioEstado) {
                $this->actualizarContratoVigente($colaborador, $contratosEditados, $primerContrato, $principal, $base);
            }

            $this->crearContratoInicialSiFalta(
                $colaborador->fresh(),
                $base,
                $cargo,
                $data['area'] ?? null,
                $registradoPor,
            );

            $info = $cambioEstado
                ? null
                : $this->cargoHistorial->registrarCambio(
                    $colaborador,
                    $cargo,
                    $cargoFechaInicio,
                    $data['area'] ?? null,
                    $cargoPerfil,
                    $registrarCargoInicial,
                    $cargoPerfilNombre,
                    $forzarNuevoCargo,
                );

            if ($cambioEstado && $estadoSolicitado) {
                $this->aplicarCambioEstado($colaborador, $estadoSolicitado, $data['motivo_retiro'] ?? null, $registradoPor);
            }

            return $info;
        });
    }

    /**
     * Normaliza el payload del wizard y deja en `data` solo lo que va al colaborador.
     *
     * @return array<string, mixed>
     */
    private function prepararDatos(Colaborador $colaborador, array $data, ?Model $primerContrato): array
    {
        $principal = [
            'fecha_inicio' => array_key_exists('fecha_ingreso_empresa', $data)
                ? $data['fecha_ingreso_empresa']
                : $colaborador->fecha_ingreso_empresa,
            'fecha_fin' => array_key_exists('fecha_retiro_empresa', $data)
                ? $data['fecha_retiro_empresa']
                : $colaborador->fecha_retiro_empresa,
        ];
        $baseContrato = [
            'tipo_contrato' => $data['tipo_contrato'] ?? $colaborador->tipo_contrato,
            'tipo_contrato_otro' => $data['tipo_contrato_otro'] ?? $colaborador->tipo_contrato_otro,
            'fecha_inicio' => $principal['fecha_inicio'],
            'fecha_fin' => $principal['fecha_fin'] ?? $colaborador->contrato_fecha_hasta,
        ];
        $solicitaDatosContrato = collect([
            'tipo_contrato',
            'tipo_contrato_otro',
            'fecha_ingreso_empresa',
            'fecha_retiro_empresa',
        ])->contains(fn (string $campo) => ! empty($data[$campo]));

        if ($primerContrato && ! $primerContrato->is($this->contratoVigencia->contratoActual($colaborador))) {
            unset($data['fecha_ingreso_empresa'], $data['fecha_retiro_empresa']);
        }

        $datosNuevoContrato = collect(self::CAMPOS_NUEVO_CONTRATO)
            ->mapWithKeys(fn ($campo) => [$campo => $data['nuevo_'.$campo] ?? null])
            ->all();
        $contratosEditados = $this->lista($data['contratos_editados'] ?? []);
        $cargosEditados = $this->lista($data['cargos_editados'] ?? []);
        $registrarCargoInicial = $this->bandera($data, 'registrar_cargo_inicial');
        $forzarNuevoCargo = $this->bandera($data, 'forzar_nuevo_cargo');
        $solicitaNuevoContrato = $this->bandera($data, 'es_nuevo_contrato');

        $data = Arr::except($data, [
            ...$this->camposTransitorios(),
            'tipo_contrato',
            'tipo_contrato_otro',
            'fecha_ingreso_empresa',
            'fecha_retiro_empresa',
        ]);
        $cargo = $data['cargo'] ?? null;
        $cargoFechaInicio = $data['cargo_fecha_inicio'] ?? null;
        $cargoPerfilNombre = $data['perfil_nombre'] ?? null;
        $cargoPerfil = $data['perfil'] ?? null;
        $data = Arr::except($data, self::CAMPOS_CARGO);

        return compact(
            'data',
            'principal',
            'baseContrato',
            'solicitaDatosContrato',
            'datosNuevoContrato',
            'contratosEditados',
            'cargosEditados',
            'registrarCargoInicial',
            'forzarNuevoCargo',
            'solicitaNuevoContrato',
            'cargo',
            'cargoFechaInicio',
            'cargoPerfilNombre',
            'cargoPerfil',
        );
    }

    /** @param  array<int, array<string, mixed>>  $contratosEditados  Indexado por id */
    private function aplicarContratosEditados(Colaborador $colaborador, array $contratosEditados): void
    {
        $colaborador->contratos()->whereKey(array_keys($contratosEditados))->get()->each(
            fn ($contrato) => $this->contratoVigencia->actualizarContrato($colaborador, $contrato, [
                ...$this->combinar($contratosEditados[$contrato->id], $contrato, ['tipo_contrato', 'tipo_contrato_otro', 'fecha_inicio']),
                // Si la clave viene en el payload se respeta, incluso vacía, para poder quitar la fecha.
                'fecha_fin' => array_key_exists('fecha_fin', $contratosEditados[$contrato->id])
                    ? ($contratosEditados[$contrato->id]['fecha_fin'] ?: null)
                    : $contrato->fecha_fin,
            ]),
        );
    }

    /** @param  array<int, array<string, mixed>>  $cargosEditados  Indexado por id */
    private function aplicarCargosEditados(Colaborador $colaborador, array $cargosEditados): void
    {
        $colaborador->cargos()->whereKey(array_keys($cargosEditados))->get()->each(function ($cargoHist) use ($colaborador, $cargosEditados) {
            $cargoData = $cargosEditados[$cargoHist->id];

            $cargoHist->update([
                ...$this->combinar($cargoData, $cargoHist, ['cargo', 'area', 'perfil_nombre', 'perfil', 'fecha_inicio', 'estado']),
                'fecha_fin' => ($cargoData['fecha_fin'] ?? null) ?: null,
            ]);

            if ($cargoHist->estado === 'ACTIVO') {
                $colaborador->update([
                    'cargo' => $cargoHist->cargo,
                    ...(! empty($cargoHist->area) ? ['area' => $cargoHist->area] : []),
                ]);
            }
        });
    }

    private function crearContratoNuevo(
        Colaborador $colaborador,
        array $datosNuevoContrato,
        array $base,
        array $cargoDatos,
        ?string $area,
        bool $cambioEstado,
        ?int $registradoPor,
    ): void {
        $cargoContrato = $datosNuevoContrato['cargo'] ?: $cargoDatos['cargo'];
        $areaContrato = $datosNuevoContrato['area'] ?: ($area ?? $colaborador->area);
        $fechaInicioContrato = $cambioEstado
            ? $cargoDatos['fecha_inicio']
            : ($datosNuevoContrato['fecha_inicio'] ?: $base['fecha_inicio']);
        $fechaFinContrato = $datosNuevoContrato['fecha_fin'] ?: $base['fecha_fin'];

        $this->contratoVigencia->crearContratoActual($colaborador, [
            'tipo_contrato' => $datosNuevoContrato['tipo_contrato'] ?: $base['tipo_contrato'],
            'tipo_contrato_otro' => $datosNuevoContrato['tipo_contrato_otro'],
            'fecha_inicio' => $datosNuevoContrato['fecha_inicio'] ?: $base['fecha_inicio'],
            'fecha_fin' => $fechaFinContrato,
            'cargo' => $cargoContrato,
            'area' => $areaContrato,
            'registrado_por' => $registradoPor,
        ]);

        if (! $cargoContrato || ! $fechaInicioContrato) {
            return;
        }

        $this->cargoHistorial->asignar(
            $colaborador,
            $cargoContrato,
            $fechaInicioContrato,
            $areaContrato,
            $cargoDatos['perfil'],
            $cambioEstado,
            $cargoDatos['perfil_nombre'],
        );

    }

    private function actualizarContratoVigente(
        Colaborador $colaborador,
        array $contratosEditados,
        ?Model $primerContrato,
        array $principal,
        array $base,
    ): void {
        if (! $contratoActual = $this->contratoVigencia->contratoActual($colaborador)) {
            return;
        }

        $contratoActual->refresh();

        $conservarFechas = isset($contratosEditados[$contratoActual->id])
            || ($primerContrato && ! $primerContrato->is($contratoActual));

        $this->contratoVigencia->actualizarContrato($colaborador, $contratoActual, [
            'tipo_contrato' => $base['tipo_contrato'],
            'tipo_contrato_otro' => $base['tipo_contrato_otro'],
            ...($conservarFechas
                ? ['fecha_inicio' => $contratoActual->fecha_inicio, 'fecha_fin' => $contratoActual->fecha_fin]
                : [
                    'fecha_inicio' => $principal['fecha_inicio'] ?? $base['fecha_inicio'],
                    'fecha_fin' => $principal['fecha_fin'] ?? $base['fecha_fin'],
                ]),
        ]);
    }

    private function crearContratoInicialSiFalta(
        Colaborador $colaborador,
        array $base,
        ?string $cargo,
        ?string $area,
        ?int $registradoPor,
    ): void
    {
        if (! $base['fecha_inicio'] || $colaborador->contratos()->exists()) {
            return;
        }

        $this->contratoVigencia->crearContratoInicialSiFalta($colaborador, [
            'tipo_contrato' => $base['tipo_contrato'],
            'tipo_contrato_otro' => $base['tipo_contrato_otro'],
            'cargo' => $cargo ?? $colaborador->cargo,
            'area' => $area ?? $colaborador->area,
            'fecha_inicio' => $base['fecha_inicio'],
            'fecha_fin' => $base['fecha_fin'],
            'registrado_por' => $registradoPor,
        ]);
    }

    private function aplicarCambioEstado(
        Colaborador $colaborador,
        bool $estadoSolicitado,
        ?string $motivoRetiro,
        ?int $registradoPor,
    ): void {
        $colaborador->update(['is_active' => $estadoSolicitado]);
        $colaborador->user?->update(['is_active' => $estadoSolicitado]);
        $colaborador->activacionHistorial()->create([
            'is_active' => $estadoSolicitado,
            'tipo' => $estadoSolicitado ? 'activacion' : 'desactivacion',
            'fecha' => now(),
            'motivo' => $estadoSolicitado
                ? 'Reactivación registrada desde el wizard'
                : ($motivoRetiro ?: 'Desactivación registrada desde el wizard'),
            'observaciones' => 'Cambio de estado registrado junto con un nuevo contrato y cargo.',
            'user_id' => $registradoPor,
        ]);

        $fechaRetiroCierre = $estadoSolicitado ? null : $colaborador->fresh()->fecha_retiro_empresa;

        collect($fechaRetiroCierre ? $colaborador->cargos()->where('estado', 'ACTIVO')->whereNull('fecha_fin')->get() : [])
            ->each(fn ($cargoActivo) => $cargoActivo->update([
                'fecha_fin' => $fechaRetiroCierre->toDateString(),
                'estado' => 'INACTIVO',
            ]));
    }

    /** Campos del wizard que no pertenecen a la tabla del colaborador. */
    private function camposTransitorios(): array
    {
        return [
            ...ColaboradorDocumentoCampos::paso3(),
            'is_active',
            'fecha_finalizacion',
            'es_nuevo_contrato',
            'contratos_editados',
            'cargos_editados',
            'registrar_cargo_inicial',
            'forzar_nuevo_cargo',
            ...array_map(fn ($campo) => 'nuevo_'.$campo, self::CAMPOS_NUEVO_CONTRATO),
        ];
    }

    /**
     * Acepta JSON o array y devuelve los ítems válidos indexados por su `id`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lista(mixed $valor): array
    {
        $lista = is_array($valor) ? $valor : json_decode((string) $valor, true);

        return collect(is_array($lista) ? $lista : [])
            ->filter(fn ($item) => is_array($item) && ! empty($item['id']))
            ->keyBy('id')
            ->all();
    }

    private function bandera(array $data, string $campo): bool
    {
        return filter_var($data[$campo] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** Valores del payload, con el valor actual del modelo como respaldo. */
    private function combinar(array $payload, Model $actual, array $campos): array
    {
        return collect($campos)
            ->mapWithKeys(fn ($campo) => [$campo => $payload[$campo] ?? $actual->{$campo}])
            ->all();
    }
}