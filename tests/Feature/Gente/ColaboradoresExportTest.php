<?php

namespace Tests\Feature\Gente;

use App\Exports\Gente\ColaboradoresExport;
use App\Models\Seguridad\Colaborador;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ColaboradoresExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_includes_the_independent_profile_field(): void
    {
        Colaborador::create([
            'cedula' => '900100407',
            'nombres' => 'Perfil',
            'apellidos' => 'Exportado',
            'estado_registro' => 'completo',
            'wizard_step' => 4,
            'perfil_configuracion' => 'PERFIL OPERATIVO',
        ]);

        $contenido = Excel::raw(new ColaboradoresExport(), \Maatwebsite\Excel\Excel::XLSX);
        $archivoTemporal = tempnam(sys_get_temp_dir(), 'colaboradores-export-');

        try {
            file_put_contents($archivoTemporal, $contenido);
            $hoja = IOFactory::load($archivoTemporal)->getActiveSheet();
            $encabezados = $hoja->rangeToArray('A2:'.$hoja->getHighestColumn().'2')[0];
            $columnaPerfil = array_search('PERFIL', $encabezados, true);

            $this->assertNotFalse($columnaPerfil);
            $this->assertSame(
                'PERFIL OPERATIVO',
                $hoja->getCellByColumnAndRow($columnaPerfil + 1, 3)->getValue(),
            );
        } finally {
            unlink($archivoTemporal);
        }
    }
}
