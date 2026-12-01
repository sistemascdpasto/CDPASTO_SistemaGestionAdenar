<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OPCIONES = [
        'eps' => [
            'EMSSANAR',
            'SANITAS',
            'FAMISANAR',
            'NUEVA EPS',
            'MALLAMAS',
            'ASMET SALUD',
        ],
        'afp' => [
            'PORVENIR',
            'PROTECCIÓN',
            'COLPENSIONES',
            'FONDO NACIONAL DEL AHORRO',
        ],
        'arl' => [
            'ARL Positiva',
            'ARL SURA',
            'Riesgos Laborales Colmena',
            'Seguros Bolívar',
            'AXA Colpatria',
            'MAPFRE Colombia',
            'Seguros de Vida Alfa',
            'La Equidad Seguros',
            'Seguros de Vida Aurora',
        ],
        'tipo_contrato' => [
            'Contrato a término indefinido',
            'Contrato a término fijo',
            'Contrato por duración de obra o labor determinada',
            'Contrato ocasional, accidental o transitorio',
            'Contrato de aprendizaje — SENA',
            'Contrato de Aprendiz',
        ],
    ];

    private const TIPOS_DOCUMENTO = [
        'Cédula de ciudadanía',
        'Tarjeta de identidad',
        'Cédula de extranjería',
        'Pasaporte',
        'Permiso Especial de Permanencia (PEP)',
        'Registro civil',
    ];

    public function up(): void
    {
        $ahora = now();

        foreach (self::OPCIONES as $categoria => $nombres) {
            foreach ($nombres as $nombre) {
                DB::table('opciones_catalogo')->insertOrIgnore([
                    'categoria' => $categoria,
                    'nombre' => $nombre,
                    'es_personalizado' => false,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }

        $estadosCiviles = DB::table('colaboradores')
            ->whereNotNull('estado_civil')
            ->where('estado_civil', '!=', '')
            ->distinct()
            ->pluck('estado_civil');

        foreach ($estadosCiviles as $nombre) {
            DB::table('opciones_catalogo')->insertOrIgnore([
                'categoria' => 'estado_civil',
                'nombre' => trim($nombre),
                'es_personalizado' => false,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        foreach (self::TIPOS_DOCUMENTO as $nombre) {
            DB::table('tipos_documento')->insertOrIgnore([
                'nombre' => $nombre,
                'es_personalizado' => false,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::OPCIONES as $categoria => $nombres) {
            DB::table('opciones_catalogo')
                ->where('categoria', $categoria)
                ->where('es_personalizado', false)
                ->whereIn('nombre', $nombres)
                ->delete();
        }

        DB::table('tipos_documento')
            ->where('es_personalizado', false)
            ->whereIn('nombre', self::TIPOS_DOCUMENTO)
            ->delete();
    }
};
