<?php

namespace App\Http\Controllers\Gente;

use App\Http\Controllers\Controller;
use App\Models\Gente\OpcionCatalogo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OpcionCatalogoController extends Controller
{
    /**
     * Categorías gestionables y su etiqueta visible.
     */
    public const CATEGORIAS = [
        'eps'           => 'EPS',
        'afp'           => 'AFP',
        'arl'           => 'ARL',
        'estado_civil'  => 'Estado civil',
        'tipo_contrato' => 'Tipo de contrato',
        'area'          => 'Área / Dependencia',
        'centro'        => 'Centro',
        'perfil_colaborador' => 'Perfil',
        'centro_trabajo' => 'Centro de trabajo',
    ];

    /**
     * Tabla, columna y valor vacío de las referencias de cada categoría.
     */
    private const REFERENCIAS = [
        'eps' => [['colaboradores', 'eps', null]],
        'afp' => [['colaboradores', 'afp', null]],
        'arl' => [['colaboradores', 'arl', null]],
        'estado_civil' => [['colaboradores', 'estado_civil', null]],
        'tipo_contrato' => [
            ['colaboradores', 'tipo_contrato', null],
            ['colaborador_contratos', 'tipo_contrato', ''],
            ['colaborador_documentos', 'tipo_contrato', null],
        ],
        'area' => [
            ['colaboradores', 'area', null],
            ['cargos', 'area', null],
            ['colaborador_cargos', 'area', null],
            ['colaborador_contratos', 'area', null],
        ],
        'centro' => [
            ['colaboradores', 'centro', null],
            ['dpo_academy', 'centro', null],
            ['checklist_vehiculos', 'centro', null],
            ['medicion_tiempos_inventario', 'centro', null],
            ['vehiculos', 'centro', null],
            ['modulaciones', 'centro', null],
            ['eventos_tripulacion', 'centro', null],
            ['compensaciones_variables_diarias', 'centro', null],
        ],
        'perfil_colaborador' => [['colaboradores', 'perfil_configuracion', null]],
        'centro_trabajo' => [['colaboradores', 'centro_trabajo', null]],
    ];

    private const VALORES_RESERVADOS = [
        'area' => ['OPERATIVA', 'ADMINISTRATIVA'],
        'centro' => ['UC', 'UD'],
    ];

    public function store(Request $request): RedirectResponse
    {
        if (is_string($request->input('categoria')) && is_string($request->input('nombre'))) {
            $request->merge([
                'nombre' => $this->normalizarNombre(
                    (string) $request->input('categoria'),
                    $request->input('nombre'),
                ),
            ]);
        }

        $reglasNombre = ['required', 'string', 'max:100'];
        if ($request->categoria === 'area') {
            $reglasNombre[] = Rule::in(self::VALORES_RESERVADOS['area']);
        }

        $request->validate([
            'categoria' => ['required', 'string', 'in:' . implode(',', array_keys(self::CATEGORIAS))],
            'nombre'    => $reglasNombre,
        ]);

        $nombre = $this->normalizarNombre($request->categoria, $request->nombre);

        OpcionCatalogo::firstOrCreate(
            ['categoria' => $request->categoria, 'nombre' => $nombre],
            ['es_personalizado' => true],
        );

        return back()->with('status', 'Opción agregada correctamente.');
    }

    public function update(Request $request, OpcionCatalogo $opcionCatalogo): RedirectResponse
    {
        if (is_string($request->input('nombre'))) {
            $request->merge([
                'nombre' => $this->normalizarNombre(
                    $opcionCatalogo->categoria,
                    $request->input('nombre'),
                ),
            ]);
        }

        $reglasNombre = ['required', 'string', 'max:100'];
        if ($opcionCatalogo->categoria === 'area') {
            $reglasNombre[] = Rule::in(self::VALORES_RESERVADOS['area']);
        }

        $validated = $request->validate([
            'nombre' => $reglasNombre,
        ]);

        $nuevoNombre = $this->normalizarNombre($opcionCatalogo->categoria, $validated['nombre']);
        $nombreAnterior = $opcionCatalogo->nombre;
        $nombreAnteriorNormalizado = $this->normalizarNombre($opcionCatalogo->categoria, $nombreAnterior);

        if (
            $nombreAnteriorNormalizado !== $nuevoNombre
            && $this->esValorReservadoEnUso($opcionCatalogo)
        ) {
            return back()
                ->withErrors(['nombre' => "No se puede cambiar \"{$nombreAnterior}\" mientras tenga referencias activas."])
                ->withInput();
        }

        $duplicado = OpcionCatalogo::query()
            ->where('categoria', $opcionCatalogo->categoria)
            ->where('id', '!=', $opcionCatalogo->id)
            ->whereRaw('UPPER(TRIM(nombre)) = ?', [mb_strtoupper($nuevoNombre, 'UTF-8')])
            ->exists();

        if ($duplicado) {
            return back()->withErrors(['nombre' => 'Ya existe una opción con ese nombre.'])->withInput();
        }

        DB::transaction(function () use ($opcionCatalogo, $nombreAnterior, $nuevoNombre): void {
            $opcionCatalogo->update(['nombre' => $nuevoNombre]);

            foreach (self::REFERENCIAS[$opcionCatalogo->categoria] ?? [] as [$tabla, $columna]) {
                $this->referenciasConNombre($tabla, $columna, $nombreAnterior)
                    ->update([$columna => $nuevoNombre]);
            }
        });

        return back()->with('status', 'Opción actualizada correctamente.');
    }

    public function destroy(OpcionCatalogo $opcionCatalogo): RedirectResponse
    {
        $error = DB::transaction(function () use ($opcionCatalogo): ?string {
            $referencias = self::REFERENCIAS[$opcionCatalogo->categoria] ?? [];
            $enUso = collect($referencias)->contains(
                fn (array $referencia): bool => $this->referenciasConNombre(
                    $referencia[0],
                    $referencia[1],
                    $opcionCatalogo->nombre,
                )->exists(),
            );

            if ($opcionCatalogo->categoria === 'arl' && $enUso) {
                return 'arl';
            }

            if ($enUso && $this->esValorReservado($opcionCatalogo)) {
                return 'reservado';
            }

            foreach ($referencias as [$tabla, $columna, $valorVacio]) {
                $this->referenciasConNombre($tabla, $columna, $opcionCatalogo->nombre)
                    ->update([$columna => $valorVacio]);
            }

            $opcionCatalogo->delete();

            return null;
        });

        if ($error === 'arl') {
            return back()->withErrors([
                'opcionCatalogo' => 'No se puede eliminar esta ARL mientras esté asignada a colaboradores. Cambie primero su ARL.',
            ]);
        }

        if ($error === 'reservado') {
            return back()->withErrors([
                'opcionCatalogo' => "No se puede eliminar \"{$opcionCatalogo->nombre}\" mientras existan registros que lo usan.",
            ]);
        }

        return back()->with('status', 'Opción eliminada. Los registros que la usaban quedaron sin ese valor.');
    }

    private function normalizarNombre(string $categoria, string $nombre): string
    {
        if ($categoria === 'area') {
            return OpcionCatalogo::normalizarArea($nombre) ?? '';
        }

        $nombre = trim($nombre);

        return $categoria === 'centro'
            && in_array(mb_strtoupper($nombre, 'UTF-8'), self::VALORES_RESERVADOS['centro'], true)
                ? mb_strtoupper($nombre, 'UTF-8')
                : $nombre;
    }

    private function esValorReservado(OpcionCatalogo $opcionCatalogo): bool
    {
        $valores = self::VALORES_RESERVADOS[$opcionCatalogo->categoria] ?? [];

        return in_array(mb_strtoupper(trim($opcionCatalogo->nombre), 'UTF-8'), $valores, true);
    }

    private function esValorReservadoEnUso(OpcionCatalogo $opcionCatalogo): bool
    {
        if (! $this->esValorReservado($opcionCatalogo)) {
            return false;
        }

        foreach (self::REFERENCIAS[$opcionCatalogo->categoria] ?? [] as [$tabla, $columna]) {
            if ($this->referenciasConNombre($tabla, $columna, $opcionCatalogo->nombre)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function referenciasConNombre(string $tabla, string $columna, string $nombre): Builder
    {
        return DB::table($tabla)
            ->whereRaw("UPPER(TRIM(COALESCE({$columna}, ''))) = ?", [mb_strtoupper(trim($nombre), 'UTF-8')]);
    }
}
