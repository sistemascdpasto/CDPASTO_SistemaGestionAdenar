<?php

use App\Http\Controllers\Gente\AlertaController;
use App\Http\Controllers\Gente\AusentismoController;
use App\Http\Controllers\Gente\ColaboradorCalificacionController;
use App\Http\Controllers\Gente\ColaboradorController;
use App\Http\Controllers\Gente\ColaboradorEntrenamientoController;
use App\Http\Controllers\Gente\ColaboradorImportController;
use App\Http\Controllers\Gente\ContratosController;
use App\Http\Controllers\Gente\CorreccionMarcacionController;
use App\Http\Controllers\Gente\DpoAcademyController;
use App\Http\Controllers\Gente\GeovictoriaAsistenciaController;
use App\Http\Controllers\Gente\LlamadoAtencionController;
use App\Http\Controllers\Gente\PlanPremiacionController;
use App\Http\Controllers\Gente\PerfilCargoController;
use App\Http\Controllers\Gente\ReferenciaExternaController;
use App\Http\Controllers\Gente\ResponsableRutaController;
use App\Http\Controllers\Gente\SeguimientoPruebasController;
use App\Http\Controllers\Gente\TipoDocumentoController;
use App\Http\Controllers\Reparto\SacController;
use Illuminate\Support\Facades\Route;

// Colaboradores es propiedad de Gente (crear/importar/editar/eliminar),
// mientras que Administrador, Seguridad, Reparto y Flota conservan acceso
// de solo lectura al listado y al detalle.
//
// El grupo con "create" se registra ANTES que el de solo lectura (que trae
// "show", ruta comodín colaboradores/{colaborador}) para que Laravel no
// intente resolver GET colaboradores/create como si "create" fuera un id.
Route::middleware(['auth', 'active', 'role:Administrador|Contratos', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        Route::get('alertas', [AlertaController::class, 'index'])->name('alertas.index');
        Route::patch('alertas/{alerta}/atender', [AlertaController::class, 'atender'])->name('alertas.atender');
        Route::delete('alertas/{alerta}', [AlertaController::class, 'destroy'])->name('alertas.destroy');
    });

Route::middleware(['auth', 'active', 'role:Administrador|Gente|Contratos', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        // Rutas específicas de "colaboradores" antes del resource para que no
        // choquen con la ruta comodín colaboradores/{colaborador}.
        Route::get('colaboradores/referencias/departamentos', [ReferenciaExternaController::class, 'departamentos'])
            ->name('colaboradores.referencias.departamentos');
        Route::get('colaboradores/referencias/ciudades', [ReferenciaExternaController::class, 'ciudades'])
            ->name('colaboradores.referencias.ciudades');
        Route::get('colaboradores/referencias/buscar-departamento', [ReferenciaExternaController::class, 'buscarDepartamento'])
            ->name('colaboradores.referencias.buscar-departamento');
        Route::get('colaboradores/referencias/instituciones-sena', [ReferenciaExternaController::class, 'institucionesSena'])
            ->name('colaboradores.referencias.instituciones-sena');

        // Tipos de documento dinámicos (catálogo editable desde el wizard).
        Route::get('tipos-documento', [TipoDocumentoController::class, 'index'])
            ->name('tipos-documento.index');
        Route::post('tipos-documento', [TipoDocumentoController::class, 'store'])
            ->name('tipos-documento.store');
        Route::patch('tipos-documento/{tipoDocumento}', [TipoDocumentoController::class, 'update'])
            ->name('tipos-documento.update');
        Route::delete('tipos-documento/{tipoDocumento}', [TipoDocumentoController::class, 'destroy'])
            ->name('tipos-documento.destroy');

        // Opciones de catálogo (EPS, AFP, ARL, estado civil, tipo contrato, área, centro, etc.)
        Route::post('opciones-catalogo', [\App\Http\Controllers\Gente\OpcionCatalogoController::class, 'store'])
            ->name('opciones-catalogo.store');
        Route::patch('opciones-catalogo/{opcionCatalogo}', [\App\Http\Controllers\Gente\OpcionCatalogoController::class, 'update'])
            ->name('opciones-catalogo.update');
        Route::delete('opciones-catalogo/{opcionCatalogo}', [\App\Http\Controllers\Gente\OpcionCatalogoController::class, 'destroy'])
            ->name('opciones-catalogo.destroy');

        // Cargos del catálogo (sincronizados desde GeoVictoria + manuales)
        Route::patch('cargos/{cargo}', [\App\Http\Controllers\Gente\CargoController::class, 'update'])
            ->name('cargos.update');
        Route::delete('cargos/{cargo}', [\App\Http\Controllers\Gente\CargoController::class, 'destroy'])
            ->name('cargos.destroy');

        // Perfiles / funciones de cargo
        Route::patch('perfiles-cargos/{perfilCargo}', [PerfilCargoController::class, 'update'])
            ->name('perfiles-cargos.update');
        Route::delete('perfiles-cargos/{perfilCargo}', [PerfilCargoController::class, 'destroy'])
            ->name('perfiles-cargos.destroy');

        // Configuración del formulario de colaboradores
        Route::get('configuracion-catalogo', [\App\Http\Controllers\Gente\ConfiguracionCatalogoController::class, 'index'])
            ->name('configuracion-catalogo.index');

        // Carga masiva desde el Excel de nómina ("BASE ACTUALIZADA").
        Route::post('colaboradores/importar', [ColaboradorImportController::class, 'store'])
            ->name('colaboradores.importar');

        // SAC — accesible desde el módulo Gente (lectura para todos los roles del grupo)
        Route::get('sac', [SacController::class, 'index'])->name('sac.index');
        Route::get('sac/exportar', [SacController::class, 'exportar'])->name('sac.exportar');
        Route::get('sac/plantilla', [SacController::class, 'plantilla'])->name('sac.plantilla');
        Route::middleware('role:Administrador|Gente')->group(function () {
            Route::post('sac/importar', [SacController::class, 'importar'])->name('sac.importar');
            Route::post('sac/limpiar', [SacController::class, 'limpiar'])->name('sac.limpiar');
        });
        Route::get('colaboradores/exportar', [ColaboradorController::class, 'exportar'])
            ->name('colaboradores.exportar');
        Route::post('perfiles-cargos', [PerfilCargoController::class, 'store'])
            ->name('perfiles-cargos.store');

        // El pluralizador en inglés de Laravel no singulariza bien "colaboradores"
        // (produce "colaboradore"), así que se fuerza el nombre del parámetro.
        Route::resource('colaboradores', ColaboradorController::class)
            ->parameters(['colaboradores' => 'colaborador'])
            ->only(['create', 'store', 'edit', 'update', 'destroy']);

        // Wizard multipaso de colaboradores (HU01/HU02): cada paso persiste su
        // porción de datos por separado; el paso 4 marca el registro completo.
        // También es la vista de "editar" (ColaboradorController::edit delega
        // en wizard()), así que va en el grupo de escritura.
        Route::get('colaboradores/{colaborador}/wizard', [ColaboradorController::class, 'wizard'])
            ->name('colaboradores.wizard');
        Route::patch('colaboradores/{colaborador}/paso-1', [ColaboradorController::class, 'updatePaso1'])
            ->name('colaboradores.paso1.update');
        Route::post('colaboradores/{colaborador}/foto', [ColaboradorController::class, 'updateFoto'])
            ->name('colaboradores.foto.update');
        Route::delete('colaboradores/{colaborador}/foto', [ColaboradorController::class, 'destroyFoto'])
            ->name('colaboradores.foto.destroy');
        Route::delete('colaboradores/{colaborador}/documentos/{documento}', [ColaboradorController::class, 'destroyDocumento'])
            ->name('colaboradores.documentos.destroy');
        Route::delete('colaboradores/{colaborador}/documentos-legado/{campo}', [ColaboradorController::class, 'destroyDocumentoLegacy'])
            ->name('colaboradores.documentos.legacy.destroy');
        Route::patch('colaboradores/{colaborador}/paso-2', [ColaboradorController::class, 'updatePaso2'])
            ->name('colaboradores.paso2.update');
        Route::patch('colaboradores/{colaborador}/paso-3', [ColaboradorController::class, 'updatePaso3'])
            ->name('colaboradores.paso3.update');
        Route::patch('colaboradores/{colaborador}/cargos/{cargo}', [ColaboradorController::class, 'updateCargo'])
            ->name('colaboradores.cargos.update')
            ->withoutScopedBindings();
        Route::delete('colaboradores/{colaborador}/cargos/{cargo}', [ColaboradorController::class, 'destroyCargo'])
            ->name('colaboradores.cargos.destroy')
            ->withoutScopedBindings();
        Route::patch('colaboradores/{colaborador}/paso-4', [ColaboradorController::class, 'updatePaso4'])
            ->name('colaboradores.paso4.update');

        // Compatibilidad: redirige el cambio de estado al paso 3 del wizard.
        Route::patch('colaboradores/{colaborador}/toggle-activo', [ColaboradorController::class, 'toggleActivo'])
            ->name('colaboradores.toggle-activo');

        // Prórroga de contrato: extiende fecha_retiro_empresa y marca la alerta como atendida.
        Route::patch('colaboradores/{colaborador}/prorrogar-contrato', [ColaboradorController::class, 'prorrogarContrato'])
            ->name('colaboradores.prorrogar-contrato');

        // Paso 5/6: registros que se acumulan durante la relación laboral,
        // gestionados desde la vista de detalle (show), no desde el wizard.
        Route::post('colaboradores/{colaborador}/llamados-atencion', [LlamadoAtencionController::class, 'store'])
            ->name('colaboradores.llamados-atencion.store');
        Route::post('colaboradores/{colaborador}/entrenamientos', [ColaboradorEntrenamientoController::class, 'store'])
            ->name('colaboradores.entrenamientos.store');

        // Plan Premiación — toggle manual de checklist
        Route::post('plan-premiacion/toggle-checklist', [PlanPremiacionController::class, 'toggleChecklist'])
            ->name('plan-premiacion.toggle-checklist');

        // Plan Premiación — toggle manual de ausentismo
        Route::post('plan-premiacion/toggle-ausentismo', [PlanPremiacionController::class, 'toggleAusentismo'])
            ->name('plan-premiacion.toggle-ausentismo');

        // Plan Premiación UC — toggle manual de Pausas Activas y EPP
        Route::post('plan-premiacion/toggle-seguridad', [PlanPremiacionController::class, 'toggleSeguridad'])
            ->name('plan-premiacion.toggle-seguridad');

        // Plan Premiación UD — toggle manual de Ausentismo y Llegadas Tarde
        Route::post('plan-premiacion/toggle-gente', [PlanPremiacionController::class, 'toggleGente'])
            ->name('plan-premiacion.toggle-gente');

        // Seguimiento de Pruebas y Plan Padrino (7, 30 y 90 días)
        Route::get('plan-padrinos', [SeguimientoPruebasController::class, 'index'])
            ->name('plan-padrinos.index');
        Route::post('plan-padrinos/toggle', [SeguimientoPruebasController::class, 'toggle'])
            ->name('plan-padrinos.toggle');
        Route::post('plan-padrinos/criterios/autonomia', [SeguimientoPruebasController::class, 'updateAutonomia'])
            ->name('plan-padrinos.criterios.autonomia');
        Route::post('plan-padrinos/criterios/importar', [SeguimientoPruebasController::class, 'importarCriterios'])
            ->name('plan-padrinos.criterios.importar');
        Route::post('plan-padrinos/criterios/limpiar', [SeguimientoPruebasController::class, 'limpiarCriterios'])
            ->name('plan-padrinos.criterios.limpiar');
        Route::post('plan-padrinos/criterios/toggle-indicador', [SeguimientoPruebasController::class, 'toggleIndicador'])
            ->name('plan-padrinos.criterios.toggle-indicador');
        Route::post('plan-padrinos/criterios/columna-extra', [SeguimientoPruebasController::class, 'crearColumnaExtra'])
            ->name('plan-padrinos.criterios.columna-extra.crear');
        Route::delete('plan-padrinos/criterios/columna-extra/{columna}', [SeguimientoPruebasController::class, 'eliminarColumnaExtra'])
            ->name('plan-padrinos.criterios.columna-extra.eliminar');
        Route::post('plan-padrinos/criterios/columna-extra/{columna}/toggle', [SeguimientoPruebasController::class, 'toggleColumnaExtraValor'])
            ->name('plan-padrinos.criterios.columna-extra.toggle');
        Route::post('plan-padrinos/criterios/rol-padrino', [SeguimientoPruebasController::class, 'updateRolPadrino'])
            ->name('plan-padrinos.criterios.rol-padrino');
        Route::post('plan-padrinos/padrinos/mensaje', [SeguimientoPruebasController::class, 'updateMensajePadrino'])
            ->name('plan-padrinos.padrinos.mensaje');
        Route::post('plan-padrinos/apadrinados/asignar-padrino', [SeguimientoPruebasController::class, 'asignarPadrino'])
            ->name('plan-padrinos.apadrinados.asignar-padrino');

        // Calificaciones de Módulos (Escritura: Importar / Limpiar)
        Route::post('calificaciones/importar', [ColaboradorCalificacionController::class, 'importar'])
            ->name('calificaciones.importar');
        Route::post('calificaciones/limpiar', [ColaboradorCalificacionController::class, 'limpiar'])
            ->name('calificaciones.limpiar');

        // DPO Academy (Escritura: Importar / Limpiar)
        Route::post('dpo-academy/importar', [DpoAcademyController::class, 'importar'])
            ->name('dpo-academy.importar');
        Route::post('dpo-academy/limpiar', [DpoAcademyController::class, 'limpiar'])
            ->name('dpo-academy.limpiar');

        // Ausentismo (Escritura: Importar / Limpiar)
        Route::post('ausentismo/importar', [AusentismoController::class, 'importar'])
            ->name('ausentismo.importar');
        Route::post('ausentismo/limpiar', [AusentismoController::class, 'limpiar'])
            ->name('ausentismo.limpiar');

        // Contratos - Subir y eliminar documentación de contrato
        Route::get('contratos/{colaborador}/archivos/{tipo}/{registro}', [ContratosController::class, 'descargarArchivo'])
            ->name('contratos.archivos.download');
        Route::post('contratos/{colaborador}/documentos', [ContratosController::class, 'storeDocumentos'])
            ->name('contratos.documentos.store');
        Route::delete('contratos/{colaborador}/documentos/{documento}', [ContratosController::class, 'destroyDocumento'])
            ->name('contratos.documentos.destroy');
        Route::patch('contratos/{colaborador}/documentos/{documento}/archivo', [ContratosController::class, 'clearArchivoDocumento'])
            ->name('contratos.documentos.archivo.clear');
        Route::post('contratos/{colaborador}/preavisos', [ContratosController::class, 'storePreaviso'])
            ->name('contratos.preavisos.store');
        Route::post('contratos/{colaborador}/prorrogas/{prorroga}/documento', [ContratosController::class, 'storeDocumentoProrroga'])
            ->name('contratos.prorrogas.documento.store');
        Route::patch('contratos/{colaborador}/prorrogas/{prorroga}', [ContratosController::class, 'updateProrroga'])
            ->name('contratos.prorrogas.update');
        Route::delete('contratos/{colaborador}/prorrogas/{prorroga}', [ContratosController::class, 'destroyProrroga'])
            ->name('contratos.prorrogas.destroy');
        Route::patch('contratos/{colaborador}/datos', [ContratosController::class, 'updateDatosContrato'])
            ->name('contratos.datos.update');
        Route::delete('contratos/{colaborador}/datos', [ContratosController::class, 'destroyDatosContrato'])
            ->name('contratos.datos.destroy');
        Route::patch('contratos/{colaborador}/historial/{contrato}', [ContratosController::class, 'updateContratoHistorial'])
            ->name('contratos.historial.update')
            ->withoutScopedBindings();
        Route::delete('contratos/{colaborador}/historial/{contrato}', [ContratosController::class, 'destroyContratoHistorial'])
            ->name('contratos.historial.destroy')
            ->withoutScopedBindings();
        Route::delete('contratos/{colaborador}/antecedente', [ContratosController::class, 'destroyAntecedente'])
            ->name('contratos.antecedente.destroy');
        Route::delete('contratos/{colaborador}/prorrogas/{prorroga}/documento', [ContratosController::class, 'destroyDocumentoProrroga'])
            ->name('contratos.prorrogas.documento.destroy');

        // Historial de activación / desactivación
        Route::patch('contratos/{colaborador}/activaciones/{activacion}', [ContratosController::class, 'updateActivacion'])
            ->name('contratos.activaciones.update');
        Route::delete('contratos/{colaborador}/activaciones/{activacion}', [ContratosController::class, 'destroyActivacion'])
            ->name('contratos.activaciones.destroy');

        // Responsable de Ruta - Inicio / Finalización de la verificación de carga
        Route::post('responsable-ruta/inicio', [ResponsableRutaController::class, 'storeInicio'])
            ->name('responsable-ruta.inicio');
        Route::post('responsable-ruta/finalizacion', [ResponsableRutaController::class, 'storeFin'])
            ->name('responsable-ruta.finalizacion');
    });

Route::middleware(['auth', 'active', 'role:Administrador|Seguridad|Reparto|Flota|Gente|Colaborador|Contratos', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        // Solo lectura: todos los roles de módulo pueden ver el listado y el
        // detalle de colaboradores, pero no crear/editar/importar/eliminar
        // (ver grupo role:Administrador|Gente arriba).
        Route::resource('colaboradores', ColaboradorController::class)
            ->parameters(['colaboradores' => 'colaborador'])
            ->only(['index', 'show']);
        Route::get('colaboradores/{colaborador}/foto', [ColaboradorController::class, 'descargarFoto'])
            ->name('colaboradores.foto');
        Route::get('colaboradores/{colaborador}/documentos/{documento}/descargar', [ColaboradorController::class, 'descargarDocumento'])
            ->name('colaboradores.documentos.download');
        Route::get('colaboradores/{colaborador}/documentos-legado/{campo}', [ColaboradorController::class, 'descargarDocumentoLegacy'])
            ->name('colaboradores.documentos.legacy.download');
        Route::get('colaboradores/{colaborador}/llamados-atencion/{llamado}/documento', [ColaboradorController::class, 'descargarDocumentoLlamado'])
            ->name('colaboradores.llamados-atencion.documento');

        Route::get('colaboradores/{colaborador}/pdf', [ColaboradorController::class, 'exportarPdf'])
            ->name('colaboradores.pdf');

        Route::get('plan-padrinos/alertas-bell', [SeguimientoPruebasController::class, 'alertasBell'])
            ->name('plan-padrinos.alertas-bell');
        Route::get('plan-padrinos/criterios', [SeguimientoPruebasController::class, 'criterios'])
            ->name('plan-padrinos.criterios');
        Route::get('plan-padrinos/criterios/plantilla', [SeguimientoPruebasController::class, 'plantillaCriterios'])
            ->name('plan-padrinos.criterios.plantilla');
        Route::get('plan-padrinos/padrinos', [SeguimientoPruebasController::class, 'padrinos'])
            ->name('plan-padrinos.padrinos');
        Route::get('plan-padrinos/apadrinados', [SeguimientoPruebasController::class, 'apadrinados'])
            ->name('plan-padrinos.apadrinados');
        Route::get('plan-padrinos/parejas', [SeguimientoPruebasController::class, 'parejas'])
            ->name('plan-padrinos.parejas');

        // Evidencias: accesible para Colaborador; el controlador valida pertenencia.
        Route::post('plan-padrinos/evidencias', [SeguimientoPruebasController::class, 'subirEvidencias'])
            ->name('plan-padrinos.evidencias.subir');
        Route::get('plan-padrinos/evidencias/{evidencia}', [SeguimientoPruebasController::class, 'descargarEvidencia'])
            ->name('plan-padrinos.evidencias.descargar');
        Route::delete('plan-padrinos/evidencias/{evidencia}', [SeguimientoPruebasController::class, 'eliminarEvidencia'])
            ->name('plan-padrinos.evidencias.eliminar');

        // Plan Premiación ACI (32 ACI = 100%)
        Route::get('plan-premiacion', [PlanPremiacionController::class, 'index'])
            ->name('plan-premiacion.index');
        Route::get('plan-premiacion/exportar', [PlanPremiacionController::class, 'exportar'])
            ->name('plan-premiacion.exportar');

        // Formulario Responsables de Ruta (lectura)
        Route::get('responsable-ruta', [ResponsableRutaController::class, 'index'])
            ->name('responsable-ruta.index');

        // Calificaciones (Lectura & Exportar)
        Route::get('calificaciones', [ColaboradorCalificacionController::class, 'index'])
            ->name('calificaciones.index');
        Route::get('calificaciones/exportar', [ColaboradorCalificacionController::class, 'exportar'])
            ->name('calificaciones.exportar');

        // DPO Academy (Lectura & Exportar)
        Route::get('dpo-academy', [DpoAcademyController::class, 'index'])
            ->name('dpo-academy.index');
        Route::get('dpo-academy/exportar', [DpoAcademyController::class, 'exportar'])
            ->name('dpo-academy.exportar');

        // Ausentismo (Lectura & Exportar)
        Route::get('ausentismo', [AusentismoController::class, 'index'])
            ->name('ausentismo.index');
        Route::get('ausentismo/exportar', [AusentismoController::class, 'exportar'])
            ->name('ausentismo.exportar');

        // Contratos (Lectura)
        Route::get('contratos', [ContratosController::class, 'index'])
            ->name('contratos.index');
        Route::get('contratos/exportar', [ContratosController::class, 'exportar'])
            ->name('contratos.exportar');
        Route::get('contratos/{colaborador}', [ContratosController::class, 'show'])
            ->name('contratos.show');

        // Carta de prórroga de contrato en PDF
        Route::get('contratos/{colaborador}/prorroga-pdf', [ContratosController::class, 'exportarProrrogaPdf'])
            ->name('contratos.prorroga-pdf');

        // Certificado laboral en PDF
        Route::get('contratos/{colaborador}/certificado-laboral-pdf', [ContratosController::class, 'exportarCertificadoLaboralPdf'])
            ->name('contratos.certificado-laboral-pdf');

        // Certificado laboral con funciones en PDF
        Route::get('contratos/{colaborador}/certificado-laboral-con-funciones-pdf', [ContratosController::class, 'exportarCertificadoLaboralConFuncionesPdf'])
            ->name('contratos.certificado-laboral-con-funciones-pdf');
    });

Route::middleware(['auth', 'active', 'role:Administrador|Gente|Reparto', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        // Solo lectura: los datos los genera la automatizacion GeoVictoria
        // (ver POST /api/geovictoria/asistencias), no se crean/editan desde
        // la web. Visible para Gente (dueño del módulo) y Reparto.
        Route::get('asistencia-geovictoria', [GeovictoriaAsistenciaController::class, 'index'])
            ->name('asistencia-geovictoria.index');
    });

// ─────────── Corrección de Marcaciones ────────────────────────────────────
// Escritura: solo Administrador / Gente pueden subir, confirmar la
// importación, eliminar registros y limpiar la tabla.
Route::middleware(['auth', 'active', 'role:Administrador|Gente|Seguridad', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        Route::post('correccion-marcaciones/preview', [CorreccionMarcacionController::class, 'preview'])->name('correccion-marcaciones.preview');
        Route::post('correccion-marcaciones/importar', [CorreccionMarcacionController::class, 'importar'])->name('correccion-marcaciones.importar');
        Route::post('correccion-marcaciones/limpiar', [CorreccionMarcacionController::class, 'limpiar'])->name('correccion-marcaciones.limpiar');
        Route::delete('correccion-marcaciones/{id}', [CorreccionMarcacionController::class, 'destroy'])->name('correccion-marcaciones.destroy');
    });

// Lectura + plantilla + exportación: visible para Gente, Reparto (ya que
// afecta nóminas del reparto), Administrador y Seguridad.
Route::middleware(['auth', 'active', 'role:Administrador|Seguridad|Reparto|Gente', 'submodule.access'])
    ->prefix('modules/gente')
    ->name('gente.')
    ->group(function () {
        Route::get('correccion-marcaciones', [CorreccionMarcacionController::class, 'index'])->name('correccion-marcaciones.index');
        Route::get('correccion-marcaciones/exportar.csv', [CorreccionMarcacionController::class, 'exportar'])->name('correccion-marcaciones.exportar');
        Route::get('correccion-marcaciones/plantilla.csv', [CorreccionMarcacionController::class, 'plantilla'])->name('correccion-marcaciones.plantilla');
    });
