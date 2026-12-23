<?php

use App\Http\Controllers\Convenio\CompromisosController;
use App\Http\Controllers\Convenio\ConvenioArchivoController;
use App\Http\Controllers\Convenio\ConvenioController;
use App\Http\Controllers\Convenio\ConvenioPlanTrabajoController;
use App\Http\Controllers\Convenio\ConvenioRepositorioController;
use App\Http\Controllers\Convenio\ConvenioSeguimientoController;
use Illuminate\Support\Facades\Route;

Route::controller(ConvenioPlanTrabajoController::class)->group(function () {
    Route::get('actividades-planes', 'actividades');
    Route::get('{convenio}/planes', 'contexto')->whereNumber('convenio');
    Route::get('{convenio}/planes/seleccion', 'listarSeleccion')->whereNumber('convenio');
    Route::get('{convenio}/planes/seguimiento', 'seguimiento')->whereNumber('convenio');
    Route::post('{convenio}/planes', 'guardarSeleccion')->whereNumber('convenio');
    Route::get('{convenio}/compromisos/{compromiso}/planes', 'index')->whereNumber(['convenio', 'compromiso']);
    Route::post('{convenio}/compromisos/{compromiso}/planes', 'store')->whereNumber(['convenio', 'compromiso']);
    Route::delete('{convenio}/compromisos/{compromiso}/planes/{plan}', 'eliminar')->whereNumber(['convenio', 'compromiso', 'plan']);
    Route::get('{convenio}/compromisos/{compromiso}/planes/{plan}/evidencias/{evidencia}', 'descargar')
        ->whereNumber(['convenio', 'compromiso', 'plan', 'evidencia']);
});

Route::controller(CompromisosController::class)->group(function () {

    Route::get('compromisos-actividades', 'actividades');

    Route::get('compromisos-reuniones', 'reuniones');

    Route::get('compromisos-difusiones', 'difusiones');

    Route::delete('avance-desvincular/{id}', 'avanceDesvincular');

});

Route::controller(ConvenioRepositorioController::class)->group(function () {

    Route::get('repositorio', 'index');

    Route::post('repositorio', 'store');

    Route::get('repositorio/{id}', 'download')->whereNumber('id');

    Route::delete('repositorio/{id}', 'destroy')->whereNumber('id');

    Route::put('repositorio/{id}/rename', 'rename')->whereNumber('id');

});

Route::controller(ConvenioController::class)->group(function () {

    Route::post('store', 'store');

    Route::get('', 'index');

    Route::get('informe/datos', 'datosInforme');

    Route::get('{id}', 'show');

    Route::put('{id}', 'update');

});

Route::controller(ConvenioSeguimientoController::class)->group(function () {

    Route::get('seguimiento/{convenioId}', 'seguimiento');

    Route::put('compromiso/{id}', 'actualizarCompromiso');

    Route::post('compromiso/{id}/medios', 'subirMedios');

    Route::delete('medios/{id}', 'eliminarMedio');

});

Route::controller(ConvenioArchivoController::class)->group(function () {

    Route::get('{convenioId}/archivos', 'index');

    Route::post('{convenioId}/archivos', 'store');

    Route::put('archivos/{id}', 'update');

    Route::delete('archivos/{id}', 'destroy');

});

// convenio
