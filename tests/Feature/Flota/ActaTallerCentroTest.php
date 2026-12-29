<?php

namespace Tests\Feature\Flota;

use App\Exports\Flota\ActaTallerCompletaExport;
use App\Models\Flota\ActaTaller;
use App\Models\Flota\Vehiculo;
use App\Models\Reparto\Modulacion;
use App\Models\Seguridad\Colaborador;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Smalot\PdfParser\Parser;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActaTallerCentroTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsFlota(): User
    {
        $role = Role::firstOrCreate(['name' => 'Flota', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function crearVehiculo(string $placa, string $centro): Vehiculo
    {
        return Vehiculo::create([
            'placa' => $placa,
            'centro' => $centro,
            'is_active' => true,
        ]);
    }

    private function crearActa(string $placa): ActaTaller
    {
        return ActaTaller::create([
            'numero_acta' => ActaTaller::generarNumero(),
            'placa' => $placa,
            'fecha_entrega' => now(),
            'estado_acta' => ActaTaller::ESTADO_EN_TALLER,
        ]);
    }

    public function test_index_y_dashboard_solo_muestran_actas_del_centro_seleccionado(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');
        $this->crearActa('UC123');
        $this->crearActa('UD123');

        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('filters.centro', 'UC')
                ->where('actas.total', 1)
                ->where('actas.data.0.placa', 'UC123')
                ->where('vehiculos.0', 'UC123'));

        $this->actingAs($user)->get(route('flota.actas-taller.dashboard', [
            'centro' => 'UC',
            'desde' => now()->startOfMonth()->toDateString(),
            'hasta' => now()->toDateString(),
        ]))->assertInertia(fn ($page) => $page
            ->where('filters.centro', 'UC')
            ->where('kpis.actas_creadas', 1)
            ->has('vehiculos', 1)
            ->where('vehiculos.0', 'UC123'));
    }

    public function test_dashboard_filtra_indicadores_y_graficas_por_placa(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UC124', 'UC');
        $this->crearVehiculo('UC125', 'UC');

        $actas = [
            [
                'placa' => 'UC123',
                'estado' => ActaTaller::ESTADO_EN_TALLER,
                'taller' => 'Taller pendiente',
                'fecha_entrega' => now(),
                'fecha_cierre' => null,
                'estado_novedad' => 'solucionado',
            ],
            [
                'placa' => 'UC124',
                'estado' => ActaTaller::ESTADO_CERRADA,
                'taller' => 'Taller Interno',
                'fecha_entrega' => now()->subDay(),
                'fecha_cierre' => now(),
                'estado_novedad' => 'pendiente',
            ],
            [
                'placa' => 'UC125',
                'estado' => ActaTaller::ESTADO_CERRADA,
                'taller' => 'Taller Express',
                'fecha_entrega' => now()->subHours(2),
                'fecha_cierre' => now(),
                'estado_novedad' => 'pendiente',
            ],
        ];

        foreach ($actas as $datosActa) {
            $placa = $datosActa['placa'];
            $acta = $this->crearActa($placa);
            $acta->update([
                'estado_acta' => $datosActa['estado'],
                'taller' => $datosActa['taller'],
                'fecha_entrega' => $datosActa['fecha_entrega'],
                'fecha_cierre' => $datosActa['fecha_cierre'],
            ]);
            $acta->novedades()->create([
                'titulo' => "Novedad {$placa}",
                'descripcion' => 'Revisión',
                'categoria' => 'Preventiva',
                'estado' => $datosActa['estado_novedad'],
                'fecha_reporte' => now()->toDateString(),
                'orden' => 0,
            ]);
        }

        $this->actingAs($user)->get(route('flota.actas-taller.dashboard', [
            'centro' => 'UC',
            'desde' => now()->startOfMonth()->toDateString(),
            'hasta' => now()->toDateString(),
            'placa' => 'UC123',
        ]))->assertInertia(fn ($page) => $page
            ->where('filters.placa', 'UC123')
            ->where('kpis.actas_creadas', 1)
            ->where('kpis.vehiculos_en_taller', 1)
            ->where('kpis.actas_finalizadas', 0)
            ->where('kpis.pct_cumplimiento', 0)
            ->where('vehiculos_mas_actas.0.placa', 'UC123')
            ->where('actas_por_estado.0.estado', 'Pendiente')
            ->where('actas_por_mes.0.total', 1)
            ->has('vehiculos_mas_actas.0.actas', 1)
            ->has('vehiculos', 3));

        $this->actingAs($user)->get(route('flota.actas-taller.dashboard', [
            'centro' => 'UC',
            'desde' => now()->startOfMonth()->toDateString(),
            'hasta' => now()->toDateString(),
        ]))->assertInertia(fn ($page) => $page
            ->where('kpis.vehiculos_en_taller', 1)
            ->where('kpis.actas_creadas', 3)
            ->where('kpis.actas_finalizadas', 2)
            ->where('kpis.pct_cumplimiento', 67)
            ->where('kpis.taller_mejor.taller', 'Taller Express')
            ->where('kpis.taller_mejor.promedio', 0.1)
            ->where('actas_por_mes.0.total', 3)
            ->has('vehiculos_mas_actas.0.actas', 1)
            ->where('actas_por_estado.0.total', 1)
            ->where('actas_por_estado.1.total', 2));
    }

    public function test_dashboard_muestra_motivos_y_conductores_unicos_del_periodo_por_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');

        foreach (['Revisión de frenos', 'Cambio de aceite'] as $motivo) {
            $acta = $this->crearActa('UC123');
            $acta->update(['motivo_ingreso' => $motivo]);
        }

        $fechaReciente = now()->startOfMonth()->addDays(2)->toDateString();
        $fechaAnterior = now()->startOfMonth()->addDay()->toDateString();

        $reciente = Modulacion::create(['fecha' => $fechaReciente, 'centro' => 'UC']);
        $reciente->items()->create([
            'placa' => 'UC123',
            'tripulacion' => [
                ['cargo' => 'RESPONSABLE DE REPARTO', 'nombres' => 'Ana Pérez', 'cedula' => '1001'],
            ],
        ]);

        $fechaLuis = now()->startOfMonth()->addDays(3)->toDateString();
        $modulacionLuis = Modulacion::create(['fecha' => $fechaLuis, 'centro' => 'UC']);
        $modulacionLuis->items()->create([
            'placa' => 'UC123',
            'tripulacion' => [
                ['cargo' => 'RESPONSABLE DE REPARTO', 'nombres' => 'Luis Torres', 'cedula' => '1002'],
            ],
        ]);

        $anterior = Modulacion::create(['fecha' => $fechaAnterior, 'centro' => 'UC']);
        $anterior->items()->create([
            'placa' => 'UC123',
            'tripulacion' => [
                ['cargo' => 'RESPONSABLE DE REPARTO', 'nombres' => 'Ana Pérez', 'cedula' => '1001'],
            ],
        ]);

        $this->actingAs($user)->get(route('flota.actas-taller.dashboard', [
            'centro' => 'UC',
            'desde' => now()->startOfMonth()->toDateString(),
            'hasta' => now()->endOfMonth()->toDateString(),
        ]))->assertInertia(fn ($page) => $page
            ->where('actas_por_mes.0.mes', now()->format('Y-m'))
            ->where('actas_por_mes.0.total', 2)
            ->where('vehiculos_mas_actas.0.placa', 'UC123')
            ->where('vehiculos_mas_actas.0.actas.0.motivo_ingreso', 'Revisión de frenos')
            ->has('vehiculos_mas_actas.0.actas', 2)
            ->where('vehiculos_mas_actas.0.conductores.0', 'Luis Torres')
            ->where('vehiculos_mas_actas.0.conductores.1', 'Ana Pérez')
            ->has('vehiculos_mas_actas.0.conductores', 2));
    }

    public function test_el_acta_sigue_el_centro_actual_de_su_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $vehiculo = $this->crearVehiculo('UC123', 'UC');
        $this->crearActa('UC123');

        $vehiculo->update(['centro' => 'UD']);

        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page->where('actas.total', 0));
        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UD']))
            ->assertInertia(fn ($page) => $page
                ->where('actas.total', 1)
                ->where('actas.data.0.placa', 'UC123'));
    }

    public function test_store_rechaza_placas_de_otro_centro_o_sin_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UD123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('placa');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'CARRETA1',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('placa');

        $this->assertDatabaseCount('actas_taller', 0);
    }

    public function test_store_guarda_la_fk_del_vehiculo_y_conserva_la_placa_como_snapshot(): void
    {
        $user = $this->actingAsFlota();
        $vehiculo = $this->crearVehiculo('UC234', 'UC');

        $this->actingAs($user)->get(route('flota.actas-taller.create', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('vehiculos.0.id', $vehiculo->id)
                ->where('vehiculos.0.placa', $vehiculo->placa));

        $response = $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'vehiculo_id' => $vehiculo->id,
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ]);

        $acta = ActaTaller::firstOrFail();
        $response->assertRedirect(route('flota.actas-taller.show', $acta));
        $this->assertSame($vehiculo->id, $acta->vehiculo_id);
        $this->assertSame($vehiculo->id, $acta->vehiculo->id);
        $this->assertSame($vehiculo->placa, $acta->placa);
        $this->assertDatabaseHas('actas_taller', [
            'id' => $acta->id,
            'vehiculo_id' => $vehiculo->id,
            'placa' => $vehiculo->placa,
        ]);

        $this->actingAs($user)->get(route('flota.actas-taller.index', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->where('actas.total', 1)
                ->where('actas.data.0.placa', $vehiculo->placa));
    }

    public function test_update_guarda_la_fk_y_actualiza_la_placa_snapshot_del_vehiculo(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $vehiculoNuevo = $this->crearVehiculo('UC124', 'UC');
        $acta = $this->crearActa('UC123');

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'vehiculo_id' => $vehiculoNuevo->id,
        ])->assertRedirect();

        $acta->refresh();
        $this->assertSame($vehiculoNuevo->id, $acta->vehiculo_id);
        $this->assertSame($vehiculoNuevo->placa, $acta->placa);
        $this->assertSame($vehiculoNuevo->id, $acta->vehiculo->id);
    }

    public function test_create_filtra_colaboradores_por_centro_y_store_rechaza_otro_centro(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $colaboradorUc = Colaborador::create([
            'cedula' => '900000001',
            'nombres' => 'Ana',
            'apellidos' => 'UC',
            'centro' => 'UC',
            'is_active' => true,
        ]);
        $colaboradorUd = Colaborador::create([
            'cedula' => '900000002',
            'nombres' => 'Luis',
            'apellidos' => 'UD',
            'centro' => 'UD',
            'is_active' => true,
        ]);

        $this->actingAs($user)->get(route('flota.actas-taller.create', ['centro' => 'UC']))
            ->assertInertia(fn ($page) => $page
                ->has('colaboradores', 1)
                ->where('colaboradores.0.id', $colaboradorUc->id)
                ->where('colaborador_actual_id', null));

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'colaborador_id' => $colaboradorUd->id,
        ])->assertSessionHasErrors('colaborador_id');

        $this->assertDatabaseCount('actas_taller', 0);

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'colaborador_id' => $colaboradorUc->id,
        ])->assertRedirect();

        $acta = ActaTaller::firstOrFail();
        $this->assertSame($colaboradorUc->id, $acta->colaborador_id);
        $this->assertSame($user->name, $acta->quien_reporta);
        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertInertia(fn ($page) => $page
                ->where('acta_creada', true)
                ->where('acta.colaborador.nombre_completo', 'Ana UC')
                ->where('acta.colaborador.cargo', ''));
    }

    public function test_placa_no_se_reutiliza_hasta_finalizar_el_acta(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
            'estado_acta' => 'cerrada',
        ])->assertRedirect();

        $acta = ActaTaller::firstOrFail();
        $this->assertSame(ActaTaller::ESTADO_EN_TALLER, $acta->estado_acta);

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertSessionHasErrors('placa');

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'estado_acta' => ActaTaller::ESTADO_CERRADA,
        ])->assertRedirect();

        $this->actingAs($user)->post(route('flota.actas-taller.store'), [
            'centro' => 'UC',
            'placa' => 'UC123',
            'fecha_entrega' => now()->format('Y-m-d H:i'),
        ])->assertRedirect();

        $this->assertDatabaseCount('actas_taller', 2);
    }

    public function test_no_se_puede_cambiar_un_acta_a_un_vehiculo_de_otro_centro(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UD123', 'UD');
        $acta = $this->crearActa('UC123');

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'placa' => 'UD123',
        ])->assertSessionHasErrors('placa');

        $this->assertSame('UC123', $acta->fresh()->placa);
    }

    public function test_actas_legacy_sin_un_vehiculo_uc_ud_no_se_pueden_abrir(): void
    {
        $user = $this->actingAsFlota();
        $acta = $this->crearActa('CARRETA1');

        $this->actingAs($user)->get(route('flota.actas-taller.show', $acta))
            ->assertNotFound();
    }

    public function test_exporta_excel_con_todos_los_datos_de_una_sola_acta(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $this->crearVehiculo('UC124', 'UC');
        Storage::fake('public');
        $imagen = \Illuminate\Http\UploadedFile::fake()->image('foto.png', 100, 100)->getContent();
        Storage::disk('public')->put('actas-taller/imagenes/foto.png', $imagen);
        Storage::disk('public')->put('actas-taller/firmas/firma.png', $imagen);

        $acta = $this->crearActa('UC123');
        $acta->update([
            'motivo_ingreso' => 'Mantenimiento preventivo',
            'observaciones' => 'Revisar frenos',
            'nombre_entrega' => 'Nombre entrega Excel',
            'nombre_recibe' => 'Nombre recibe Excel',
            'firma_entrega' => 'actas-taller/firmas/firma.png',
            'firma_recibe' => 'actas-taller/firmas/firma.png',
        ]);
        $acta->evidencias()->create([
            'path' => 'actas-taller/imagenes/foto.png',
            'etiqueta' => 'Fotografía general Excel',
        ]);
        $acta->novedades()->create([
            'titulo' => 'Desgaste de frenos',
            'lugar_intervencion' => 'Taller interno',
            'sistemas_requieren_intervencion' => 'Sistema de frenos',
            'observacion_solucion' => 'Cambio de pastillas',
            'sustitucion_componentes' => true,
            'sustitucion_componentes_detalle' => 'Pastillas nuevas',
            'orden' => 0,
        ])->evidencias()->create([
            'acta_taller_id' => $acta->id,
            'path' => 'actas-taller/imagenes/foto.png',
            'etiqueta' => 'Fotografía novedad Excel',
        ]);
        $this->crearActa('UC124');

        Excel::fake();

        $this->actingAs($user)
            ->get(route('flota.actas-taller.exportar-acta-excel', $acta))
            ->assertOk();

        Excel::assertDownloaded(
            "acta-{$acta->numero_acta}.xlsx",
            function (ActaTallerCompletaExport $export) use ($acta): bool {
                $headings = $export->headings();
                $rows = $export->array();
                $camposRetirados = [
                    'Estado de la novedad',
                    'Kilometraje de salida',
                    'Diagnóstico del taller',
                    'Solución realizada',
                    'Estado del vehículo',
                    'Inventario',
                    'Observaciones',
                    'Observación de cierre',
                    'Responsable del taller',
                    'Cargo del responsable',
                    'Nombre de autorización',
                    'Cargo de autorización',
                    'Firma de quien entrega (URL)',
                    'Firma del responsable (URL)',
                    'Firma de autorización (URL)',
                ];

                if (
                    count($rows) !== 1
                    || count($headings) !== count($rows[0])
                    || count($export->columnWidths()) !== count($headings)
                    || array_intersect($camposRetirados, $headings) !== []
                    || in_array('Sustitución de componentes', $headings, true)
                    || ! in_array('Sustitución de componentes (novedad)', $headings, true)
                ) {
                    return false;
                }

                $columns = array_flip($headings);
                $drawings = $export->drawings();
                $coordenadasDibujos = collect($drawings)
                    ->mapWithKeys(fn ($drawing) => [$drawing->getName() => $drawing->getCoordinates()]);

                return $rows[0][$columns['N.º Acta']] === $acta->numero_acta
                    && $rows[0][$columns['Novedad']] === 'Desgaste de frenos'
                    && $rows[0][$columns['Sustitución de componentes (novedad)']] === 'Sí'
                    && $rows[0][$columns['Detalle de sustitución (novedad)']] === 'Pastillas nuevas'
                    && $rows[0][$columns['Motivo de ingreso']] === 'Mantenimiento preventivo'
                    && $rows[0][$columns['Firma y nombre de quien entrega']] === 'Nombre entrega Excel'
                    && $rows[0][$columns['Firma y nombre de quien recibe']] === 'Nombre recibe Excel'
                    && count($drawings) === 4
                    && $coordenadasDibujos->get('Firma de quien entrega') === 'AL2'
                    && $coordenadasDibujos->get('Firma de quien recibe') === 'AM2'
                    && $coordenadasDibujos->get('Fotografía general Excel') === 'AN2'
                    && $coordenadasDibujos->get('Fotografía novedad Excel') === 'AO2';
            }
        );
    }

    public function test_excel_detallado_incluye_imagenes_embebidas(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put(
            'actas-taller/imagenes/foto.png',
            \Illuminate\Http\UploadedFile::fake()->image('foto.png', 100, 100)->getContent()
        );
        Storage::disk('public')->put(
            'actas-taller/firmas/firma.png',
            \Illuminate\Http\UploadedFile::fake()->image('firma.png', 100, 100)->getContent()
        );

        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');
        $acta->update([
            'nombre_entrega' => 'Entrega prueba Excel',
            'nombre_recibe' => 'Recibe prueba Excel',
            'firma_entrega' => 'actas-taller/firmas/firma.png',
            'firma_recibe' => 'actas-taller/firmas/firma.png',
        ]);
        $acta->evidencias()->create([
            'path' => 'actas-taller/imagenes/foto.png',
            'etiqueta' => 'Fotografía del vehículo',
        ]);

        $export = new ActaTallerCompletaExport(
            $acta->load(['novedades.evidencias', 'evidencias', 'colaborador']),
            'UC'
        );
        $contenido = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
        $rutaTemporal = tempnam(sys_get_temp_dir(), 'acta-taller-');
        $archivo = new \ZipArchive();
        $abierto = false;

        try {
            file_put_contents($rutaTemporal, $contenido);
            $abierto = $archivo->open($rutaTemporal) === true;
            $this->assertTrue($abierto);
            $archivos = [];
            for ($indice = 0; $indice < $archivo->numFiles; $indice++) {
                $archivos[] = $archivo->getNameIndex($indice);
            }
            $imagenes = array_filter($archivos, fn (string $nombre) => str_starts_with($nombre, 'xl/media/'));
            $this->assertNotEmpty($imagenes, implode(', ', $archivos));
        } finally {
            if ($abierto) {
                $archivo->close();
            }
            if (is_file($rutaTemporal)) {
                unlink($rutaTemporal);
            }
        }
    }

    public function test_exporta_pdf_con_novedades_y_sin_campos_retirados(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');
        $firmaPath = 'actas-taller/firmas/firma.png';
        $fotoGeneralPath = 'actas-taller/evidencias/foto-general.png';
        $fotoNovedadPath = 'actas-taller/evidencias/foto-novedad.png';
        $imagen = \Illuminate\Http\UploadedFile::fake()->image('foto.png', 100, 100)->getContent();

        Storage::fake('public');
        Storage::disk('public')->put($firmaPath, $imagen);
        Storage::disk('public')->put($fotoGeneralPath, $imagen);
        Storage::disk('public')->put($fotoNovedadPath, $imagen);

        $acta->update([
            'kilometraje_salida' => 125500,
            'diagnostico_taller' => 'Diagnóstico PDF',
            'solucion_realizada' => 'Solución PDF',
            'observaciones' => 'Observaciones PDF',
            'observacion_cierre' => 'Cierre de prueba PDF',
            'contacto_taller' => 'Taller PDF',
            'nombre_entrega' => 'Nombre exacto de entrega PDF',
            'identificacion_entrega' => 'ID PDF',
            'cargo_entrega' => 'Encargado PDF',
            'telefono_entrega' => '3001234567',
            'nombre_recibe' => 'Nombre exacto de quien recibe PDF',
            'nombre_autorizacion' => 'Autoriza PDF',
            'estado_vehiculo' => ['luces' => 'Operativas'],
            'inventario' => ['llanta_repuesto' => true],
            'firma_entrega' => $firmaPath,
            'firma_recibe' => $firmaPath,
            'firma_autorizacion' => $firmaPath,
        ]);
        $novedad = $acta->novedades()->create([
            'titulo' => 'Novedad completa PDF',
            'descripcion' => 'Descripción completa PDF',
            'categoria' => 'Mecánica',
            'lugar_intervencion' => 'Taller PDF',
            'sistemas_requieren_intervencion' => 'Frenos',
            'estado' => 'en_revision',
            'observacion_solucion' => 'Observación de solución PDF',
            'sustitucion_componentes' => true,
            'sustitucion_componentes_detalle' => 'Componente de novedad PDF',
            'orden' => 0,
        ]);
        $acta->evidencias()->create([
            'path' => $fotoGeneralPath,
            'etiqueta' => 'Evidencia general PDF',
        ]);
        $novedad->evidencias()->create([
            'acta_taller_id' => $acta->id,
            'path' => $fotoNovedadPath,
            'etiqueta' => 'Evidencia de novedad PDF',
        ]);

        $html = view('flota.acta-taller-pdf', [
            'acta' => $acta->fresh()->load(['novedades.evidencias', 'evidencias', 'colaborador']),
            'centro' => 'UC',
        ])->render();
        $this->assertSame(4, substr_count($html, '<img src="data:image/png;base64,'));
        $posFirmaEntrega = strpos($html, 'Firma de quien entrega');
        $posNombreEntrega = strrpos($html, 'Nombre exacto de entrega PDF');
        $posFirmaRecibe = strpos($html, 'Firma de quien recibe');
        $posNombreRecibe = strrpos($html, 'Nombre exacto de quien recibe PDF');
        $this->assertNotFalse($posFirmaEntrega);
        $this->assertNotFalse($posNombreEntrega);
        $this->assertNotFalse($posFirmaRecibe);
        $this->assertNotFalse($posNombreRecibe);
        $this->assertTrue($posFirmaEntrega < $posNombreEntrega);
        $this->assertTrue($posNombreEntrega < $posFirmaRecibe);
        $this->assertTrue($posFirmaRecibe < $posNombreRecibe);

        $response = $this->actingAs($user)
            ->get(route('flota.actas-taller.exportar-acta-pdf', $acta))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $documentoPdf = (new Parser)->parseContent($response->getContent());
        $this->assertGreaterThan(0, preg_match_all('/\/Subtype\s*\/Image/', $response->getContent()));
        $mediaBox = $documentoPdf->getPages()[0]->get('MediaBox')->getDetails();
        $this->assertEquals([0, 0, 612, 792], array_values($mediaBox));

        $textoPdf = $documentoPdf->getText();

        $this->assertStringContainsString('Encargado', $textoPdf);
        $this->assertStringContainsString('Usuario que ingresa', $textoPdf);
        $this->assertStringContainsString('Identificación', $textoPdf);
        $this->assertStringContainsString('Cargo', $textoPdf);
        $this->assertStringContainsString('Teléfono / Celular', $textoPdf);
        $this->assertStringContainsString('Información del acta', $textoPdf);
        $this->assertStringContainsString('Novedades Reportadas', $textoPdf);
        $this->assertStringNotContainsString('Novedad 01', $textoPdf);
        $this->assertStringContainsString('Cargo del colaborador', $textoPdf);
        $this->assertStringContainsString('Fecha de ingreso', $textoPdf);
        $this->assertStringContainsString('Hora de ingreso', $textoPdf);
        $this->assertStringContainsString('Nombre exacto de entrega PDF', $textoPdf);
        $this->assertStringContainsString('ID PDF', $textoPdf);
        $this->assertStringContainsString('Encargado PDF', $textoPdf);
        $this->assertStringContainsString('3001234567', $textoPdf);
        $this->assertStringContainsString('Fotos generales del acta', $textoPdf);
        $this->assertStringContainsString('Componente de novedad PDF', $textoPdf);
        $this->assertStringContainsString('Observación de solución PDF', $textoPdf);
        $this->assertStringContainsString('Evidencia general PDF', $textoPdf);
        $this->assertStringContainsString('Evidencia de novedad PDF', $textoPdf);
        $this->assertStringContainsString('Nombre exacto de quien recibe PDF', $textoPdf);
        $this->assertStringNotContainsString('En revisión', $textoPdf);
        foreach ([
            '125500',
            'Diagnóstico PDF',
            'Solución PDF',
            'Observaciones PDF',
            'Cierre de prueba PDF',
            'Responsable PDF',
            'Autoriza PDF',
            'Operativas',
            'llanta_repuesto',
        ] as $campoRetirado) {
            $this->assertStringNotContainsString($campoRetirado, $textoPdf);
        }
    }

    public function test_update_rechaza_cancelar_actas_y_solo_permite_pendiente_o_finalizada(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'estado_acta' => ActaTaller::ESTADO_CANCELADA,
        ])->assertSessionHasErrors('estado_acta');

        $this->assertSame(ActaTaller::ESTADO_EN_TALLER, $acta->fresh()->estado_acta);
    }

    public function test_acta_pendiente_se_abre_en_modo_edicion_desde_la_lista(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');

        $this->actingAs($user)->get(route('flota.actas-taller.show', [
            'actasTaller' => $acta->id,
            'editar' => true,
        ]))->assertInertia(fn ($page) => $page
            ->where('editar', true)
            ->where('acta.estado_acta', ActaTaller::ESTADO_EN_TALLER));
    }

    public function test_actas_finalizadas_se_pueden_editar_y_se_eliminan_desde_el_listado(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');
        $acta->update([
            'estado_acta' => ActaTaller::ESTADO_CERRADA,
            'motivo_ingreso' => 'Motivo original',
        ]);

        $this->actingAs($user)->put(route('flota.actas-taller.update', $acta), [
            'motivo_ingreso' => 'Motivo modificado',
        ])->assertRedirect();

        $this->assertSame('Motivo modificado', $acta->fresh()->motivo_ingreso);

        $this->actingAs($user)->get(route('flota.actas-taller.show', [
            'actasTaller' => $acta->id,
            'editar' => true,
        ]))->assertInertia(fn ($page) => $page->where('editar', true));

        $this->actingAs($user)->delete(route('flota.actas-taller.destroy', $acta))
            ->assertRedirect(route('flota.actas-taller.index', ['centro' => 'UC']));

        $this->assertNotNull($acta->fresh()->deleted_at);
    }

    public function test_pdf_muestra_la_seccion_de_novedades_aunque_no_haya_registros(): void
    {
        $user = $this->actingAsFlota();
        $this->crearVehiculo('UC123', 'UC');
        $acta = $this->crearActa('UC123');

        $response = $this->actingAs($user)
            ->get(route('flota.actas-taller.exportar-acta-pdf', $acta))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $textoPdf = (new Parser)->parseContent($response->getContent())->getText();

        $this->assertStringContainsString('Novedades Reportadas', $textoPdf);
        $this->assertStringContainsString('Sin novedades registradas.', $textoPdf);
    }

    public function test_checklist_de_intervencion_solo_pertenece_a_las_novedades(): void
    {
        foreach ([
            'sustitucion_componentes',
            'sustitucion_componentes_detalle',
            'ajustes_calibraciones',
            'ajustes_calibraciones_detalle',
            'prueba_funcionamiento',
            'prueba_funcionamiento_detalle',
        ] as $field) {
            $this->assertFalse(Schema::hasColumn('actas_taller', $field));
            $this->assertTrue(Schema::hasColumn('actas_taller_novedades', $field));
        }
    }
}
