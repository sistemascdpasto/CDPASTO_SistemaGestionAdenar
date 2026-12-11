<?php

namespace App\Services\Flota;

use App\Models\Flota\VehiculoInspeccion5s;
use App\Models\Reparto\Modulacion;
use App\Models\Reparto\ModulacionItem;
use App\Models\Seguridad\Colaborador;
use Illuminate\Support\Collection;

/**
 * Consulta la planeación de Modulación y determina qué vehículos y qué
 * colaboradores están asignados a una jornada (placa + fecha + centro).
 *
 * Esta es la única fuente de verdad de acceso: si un colaborador no aparece
 * en la planeación de esa fecha, no tiene acceso a la inspección 5S.
 */
class InspeccionService5s
{
    /**
     * Devuelve los vehículos asignados al colaborador en la fecha indicada.
     * Busca en la planeación de modulación todos los items donde el colaborador
     * aparece (ya sea como responsable principal o dentro de la tripulación).
     *
     * @return Collection<int, array{
     *   modulacion_id: int,
     *   modulacion_item_id: int,
     *   placa: string,
     *   placa_adicional: string|null,
     *   centro: string,
     *   fecha: string,
     *   tripulantes: array,
     *   inspeccion_id: int|null,
     *   inspeccion_completada: bool,
     * }>
     */
    public function vehiculosDelColaborador(Colaborador $colaborador, ?string $fecha = null, ?string $hasta = null): Collection
    {
        $cedula = trim((string) ($colaborador->cedula ?? ''));
        $colaboradorId = $colaborador->id;

        // Consulta todas las jornadas hasta hoy o limita a la fecha solicitada.
        $modulaciones = Modulacion::with(['items' => fn ($query) => $query->orderBy('id')])
            ->when($fecha !== null, fn ($query) => $query->whereDate('fecha', $fecha))
            ->when($hasta !== null, fn ($query) => $query->whereDate('fecha', '<=', $hasta))
            ->orderByDesc('fecha')
            ->orderBy('id')
            ->get();

        $items = collect();

        foreach ($modulaciones as $modulacion) {
            foreach ($modulacion->items as $item) {
                if ($this->colaboradorEstaEnItem($item, $colaboradorId, $cedula)) {
                    $items->push(['modulacion' => $modulacion, 'item' => $item]);
                }
            }
        }

        $inspecciones = $items->isEmpty()
            ? collect()
            : VehiculoInspeccion5s::query()
                ->whereIn('modulacion_item_id', $items->map(fn (array $entry) => $entry['item']->id)->unique())
                ->get(['id', 'modulacion_item_id', 'colaborador_nombres'])
                ->keyBy('modulacion_item_id');

        return $items->map(function (array $entry) use ($inspecciones) {
            /** @var Modulacion $modulacion */
            $modulacion = $entry['modulacion'];
            /** @var ModulacionItem $item */
            $item = $entry['item'];

            $centro = $modulacion->centro ?? $this->inferirCentro($item->placa);
            $inspeccion = $inspecciones->get($item->id);

            return [
                'modulacion_id'          => $modulacion->id,
                'modulacion_item_id'     => $item->id,
                'placa'                  => strtoupper(trim($item->placa)),
                'placa_adicional'        => $item->placa_adicional ? strtoupper(trim($item->placa_adicional)) : null,
                'centro'                 => $centro ?? '',
                'fecha'                  => substr((string) $modulacion->fecha, 0, 10),
                'tripulantes'            => $this->tripulantesDelItem($item),
                'inspeccion_id'          => $inspeccion?->id,
                'inspeccion_completada'  => $inspeccion !== null,
                'inspeccion_realizada_por' => $inspeccion?->colaborador_nombres,
            ];
        });
    }

    /**
     * Verifica que un colaborador específico esté asignado a un item de
     * planeación (ya sea como responsable principal o dentro de la tripulación).
     */
    public function colaboradorEstaEnItem(ModulacionItem $item, int $colaboradorId, string $cedula): bool
    {
        // Comparar por colaborador_id del item principal
        if ($item->colaborador_id && (int) $item->colaborador_id === $colaboradorId) {
            return true;
        }

        // Comparar por cédula del item principal
        if ($cedula !== '' && trim((string) ($item->cedula ?? '')) === $cedula) {
            return true;
        }

        // Buscar en la tripulación (array JSON)
        foreach ($item->tripulacion ?? [] as $miembro) {
            if (! is_array($miembro)) {
                continue;
            }

            $miembroColId = isset($miembro['colaborador_id']) ? (int) $miembro['colaborador_id'] : null;
            $miembroCedula = trim((string) ($miembro['cedula'] ?? ''));

            if ($miembroColId && $miembroColId === $colaboradorId) {
                return true;
            }

            if ($cedula !== '' && $miembroCedula === $cedula) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifica que el colaborador esté asignado al item y fecha exactos.
     * Usado por el controlador para validar acceso antes de guardar.
     */
    public function validarAcceso(Colaborador $colaborador, int $modulacionItemId, string $fecha): bool
    {
        $item = ModulacionItem::with('modulacion')->find($modulacionItemId);

        if (! $item) {
            return false;
        }

        // Validar que el item pertenece a la fecha correcta
        if (! $item->modulacion || $item->modulacion->fecha !== $fecha) {
            return false;
        }

        $cedula = trim((string) ($colaborador->cedula ?? ''));

        return $this->colaboradorEstaEnItem($item, $colaborador->id, $cedula);
    }

    /**
     * Lista de tripulantes del item para mostrar en la vista.
     *
     * @return array<int, array{nombres: string, cedula: string, cargo: string}>
     */
    public function tripulantesDelItem(ModulacionItem $item): array
    {
        $tripulantes = [];

        // Responsable principal del item
        if (filled($item->nombres)) {
            $tripulantes[] = [
                'nombres' => trim((string) $item->nombres),
                'cedula'  => trim((string) ($item->cedula ?? '')),
                'cargo'   => trim((string) ($item->cargo ?? '')),
            ];
        }

        // Miembros de la tripulación del JSON
        foreach ($item->tripulacion ?? [] as $miembro) {
            if (! is_array($miembro)) {
                continue;
            }

            $nombres = trim((string) ($miembro['nombres'] ?? ''));

            if ($nombres === '') {
                continue;
            }

            $tripulantes[] = [
                'nombres' => $nombres,
                'cedula'  => trim((string) ($miembro['cedula'] ?? '')),
                'cargo'   => trim((string) ($miembro['cargo'] ?? '')),
            ];
        }

        // Deduplicar por cédula (si está disponible) o por nombre
        $vistos = [];
        $resultado = [];

        foreach ($tripulantes as $t) {
            $clave = $t['cedula'] !== '' ? $t['cedula'] : $t['nombres'];

            if (isset($vistos[$clave])) {
                continue;
            }

            $vistos[$clave] = true;
            $resultado[] = $t;
        }

        return $resultado;
    }

    /**
     * Infiere el centro de un vehículo a partir de su placa consultando la
     * tabla de flota. Solo se usa como respaldo cuando la modulación no tiene
     * el campo centro registrado (registros legacy).
     */
    private function inferirCentro(string $placa): ?string
    {
        return \App\Models\Flota\Vehiculo::where('placa', strtoupper(trim($placa)))
            ->value('centro');
    }

    /**
     * Datos completos de un item de planeación para pasar al formulario.
     * Incluye el vehículo, fecha, tripulantes y el estado de la inspección.
     *
     * @return array<string, mixed>|null
     */
    public function datosFormulario(int $modulacionItemId, string $fecha): ?array
    {
        $item = ModulacionItem::with('modulacion')->find($modulacionItemId);

        if (! $item || ! $item->modulacion) {
            return null;
        }

        if ($item->modulacion->fecha !== $fecha) {
            return null;
        }

        $modulacion = $item->modulacion;
        $centro = $modulacion->centro ?? $this->inferirCentro($item->placa);
        $placa = strtoupper(trim($item->placa));

        $inspeccion = \App\Models\Flota\VehiculoInspeccion5s::where('placa', $placa)
            ->where('fecha', $fecha)
            ->where('centro', $centro ?? '')
            ->first();

        return [
            'modulacion_id'      => $modulacion->id,
            'modulacion_item_id' => $item->id,
            'placa'              => $placa,
            'placa_adicional'    => $item->placa_adicional ? strtoupper(trim($item->placa_adicional)) : null,
            'centro'             => $centro ?? '',
            'fecha'              => $fecha,
            'tripulantes'        => $this->tripulantesDelItem($item),
            'inspeccion'         => $inspeccion,
        ];
    }
}
