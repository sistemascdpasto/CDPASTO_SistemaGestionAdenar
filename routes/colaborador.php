<?php

use App\Http\Controllers\Colaborador\CapacitacionController;
use App\Http\Controllers\Colaborador\AciPortalController;
use App\Http\Controllers\Colaborador\CombustibleVoucherController;
use App\Http\Controllers\Colaborador\CompensacionColaboradorController;
use App\Http\Controllers\Colaborador\CompensacionVariableColaboradorController;
use App\Http\Controllers\Colaborador\CondicionSaludController;
use App\Http\Controllers\Colaborador\EncuestaMorbilidadController;
use App\Http\Controllers\Colaborador\IncidenciaGeovictoriaController;
use App\Http\Controllers\Colaborador\EvaluacionOwdPortalController;
use App\Http\Controllers\Colaborador\PortalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'role:Colaborador|Administrador|Seguridad'])
    ->prefix('portal')
    ->name('portal.')
    ->group(function () {
        Route::get('/', [PortalController::class, 'index'])->name('index');
        Route::get('perfil', [PortalController::class, 'perfil'])->name('perfil');
        Route::get('pruebas', [PortalController::class, 'pruebas'])->name('pruebas');
        Route::get('mis-acis', [AciPortalController::class, 'index'])
            ->middleware('submodule.access')
            ->name('mis-acis');
        Route::get('mis-evaluaciones-owd', [EvaluacionOwdPortalController::class, 'index'])
            ->middleware('submodule.access')
            ->name('mis-evaluaciones-owd');
        Route::get('mis-rutas-reparto', [PortalController::class, 'misRutasReparto'])->name('mis-rutas-reparto');
        Route::get('mis-indicadores-reparto', [PortalController::class, 'misIndicadoresReparto'])->name('mis-indicadores-reparto');
        Route::get('mi-plan-premiacion', [PortalController::class, 'miPlanPremiacion'])->name('mi-plan-premiacion');
        Route::get('mi-plan-padrinos', [PortalController::class, 'miPlanPadrinos'])->name('mi-plan-padrinos');
        Route::get('mi-plan-padrinos/colaboradores/{colaborador}/foto', [PortalController::class, 'descargarFotoPlanPadrinos'])
            ->name('mi-plan-padrinos.foto');
        Route::get('alertas', [PortalController::class, 'alertas'])->name('alertas');
        Route::get('condicion-salud', [CondicionSaludController::class, 'create'])->name('condicion-salud');
        Route::post('condicion-salud', [CondicionSaludController::class, 'store'])->name('condicion-salud.store');
        Route::get('condicion-salud/historial', [CondicionSaludController::class, 'historial'])->name('condicion-salud.historial');

        Route::get('encuesta-morbilidad', [EncuestaMorbilidadController::class, 'create'])->name('encuesta-morbilidad');
        Route::post('encuesta-morbilidad/{encuestaMorbilidad}/guardar', [EncuestaMorbilidadController::class, 'guardar'])
            ->name('encuesta-morbilidad.guardar');
        Route::post('encuesta-morbilidad/{encuestaMorbilidad}/enviar', [EncuestaMorbilidadController::class, 'store'])
            ->name('encuesta-morbilidad.enviar');
        Route::get('encuesta-morbilidad/historial', [EncuestaMorbilidadController::class, 'historial'])
            ->name('encuesta-morbilidad.historial');
        // Capacitaciones para colaboradores
        Route::get('capacitaciones', [CapacitacionController::class, 'index'])
            ->name('capacitaciones.index');
        Route::get('capacitaciones/carpetas/{carpeta}', [CapacitacionController::class, 'showCarpeta'])
            ->name('capacitaciones.carpetas.show');
        Route::post('capacitaciones/materiales/{material}/marcar-revisada', [CapacitacionController::class, 'marcarRevisada'])
            ->name('capacitaciones.materiales.marcar-revisada');
        Route::get('capacitaciones/materiales/{material}/descargar', [CapacitacionController::class, 'descargar'])
            ->name('capacitaciones.materiales.descargar');

        Route::get('mi-compensacion', [CompensacionColaboradorController::class, 'index'])
            ->name('mi-compensacion.index');

        Route::get('mi-compensacion-variable', [CompensacionVariableColaboradorController::class, 'index'])
            ->name('mi-compensacion-variable.index');

        Route::get('mis-incidencias-geovictoria', [IncidenciaGeovictoriaController::class, 'index'])
            ->name('mis-incidencias-geovictoria.index');

        Route::get('mis-tanqueadas', [CombustibleVoucherController::class, 'index'])->name('mis-tanqueadas.index');
        Route::post('mis-tanqueadas', [CombustibleVoucherController::class, 'store'])->name('mis-tanqueadas.store');
    });
