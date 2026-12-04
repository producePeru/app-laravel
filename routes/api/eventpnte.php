<?php

use App\Http\Controllers\ComprasMyPeru\ComprasMyPeruController;
use App\Http\Controllers\ComprasMyPeru\ComprasPeruController;
use App\Http\Controllers\ComprasMyPeru\ReactivaSectorTextilController;
use App\Http\Controllers\Pnte\ActividadesPublicUgsecoController;
use App\Http\Controllers\Pnte\ActividadesUgsecoController;
use App\Http\Controllers\Pnte\ActividadPnteController;
use App\Http\Controllers\Pnte\ActividadPublicPnteController;
use App\Http\Controllers\Pnte\PnteTestController;
use App\Http\Controllers\PP03\Pp03Controller;
use Illuminate\Support\Facades\Route;

Route::controller(ActividadPnteController::class)->group(function () {

    Route::POST('store', 'store');

    Route::POST('store-pp093', 'pp093Store');

    Route::PUT('update/{id}', 'update');

    Route::GET('index', 'index');

    Route::PUT('reprogramar/{id}', 'reprogramar');

    Route::PUT('cancelar/{id}', 'cancelar');

    Route::GET('inscritos/{slug}', 'inscritosPorSlug');

    Route::GET('inscritos-pp093/{slug}', 'inscritosPP093PorSlug');

    Route::PUT('update-values-select', 'updateValuesSelect');

    Route::DELETE('delete-inscritos', 'deleteInscritos');

    Route::PUT('aprobar-evento/{id}', 'aprobarEvento');

    Route::DELETE('delete-event/{id}', 'deleteEvent'); // eliminar actividades UGGER

    // para las migraciones
    Route::POST('generar-fechas-attendance', 'generarFechasAttendance');

    Route::POST('clasificar-actividades-exacto', 'setNombreActividad');

    Route::PUT('actualizar-total-participantes', 'actualizarTotalParticipantes');

    Route::PUT('store-update-descripcion', 'storeOrUpdateDescripcion');

    Route::GET('get-descripcion-slug/{slug}', 'getDescripcionBySlug');

    Route::PUT('update-asistencia-fecha', 'updateAsistenciaFecha');

    Route::get('/evento/acceso', 'registrarAccesoToEmail');

    Route::GET('attendance-summary-slug/{slug}', 'attendanceSummaryBySlug');

    Route::GET('attendance-summary-slug-compras/{slug}', 'attendanceSummaryBySlugCompras');

    Route::GET('inscritos-por-region/{slug}', 'inscritosPorRegionSlug');

    Route::PUT('permission-to-delete/{slug}', 'permissionToDelete');

    Route::PUT('toggle-formulario-registro/{slug}', 'toggleFormularioRegistro');

    Route::PUT('toggle-switch-asistencias/{slug}', 'toggleSwitchAsistencias');

    Route::POST('envia-email-recordatorios', 'enviaEmailRecordatoriosPP093');

    Route::POST('import-empresarios-json/{slug}', 'importEmpresariosJson');

    Route::GET('inscritos-feria/{slug}', 'inscritosFeriaPorSlug');

    Route::GET('feria-papa-imagen/{image}', 'verImagenPapa');

    Route::GET('reporte-tributario/{archivo}', 'descargarReporteTributario');

    // compras myperu

    Route::PUT('update-compras-myperu/{id}', 'comprasMyPeruUpdate');

    Route::PUT('empresa-logo/{id}', 'empresaLogo');

    Route::PUT('empresa-editar-info/{id}', 'empresaEditarInfo');

});

Route::controller(PnteTestController::class)->group(function () {

    Route::PUT('pp093-save-test', 'saveTest');  // guardar las preguntas desde el Admin

    Route::GET('pp093-get-test-entrada/{slug}', 'getTestEntrada');

    Route::GET('pp093-get-test-salida/{slug}', 'getTestSalida');

    Route::POST('pp093-check-asistencia', 'checkAsistencia');

    Route::PUT('switch-test-salida/{slug}', 'switchTestOnOff');
});

Route::controller(ActividadesUgsecoController::class)->group(function () {

    Route::POST('ugseco-store', 'storeUgseco');

    Route::GET('ugseco-index', 'indexUgseco');

    Route::PUT('ugseco-update/{slug}', 'updateUgseco');

});

// COMPRAS MYPERU
Route::controller(ComprasMyPeruController::class)->group(function () {

    Route::GET('compras-myperu-calendar-events', 'eventsCalendarComprasMyperu');

    Route::POST('compras-myperu-store', 'storeComprasMyPeru');

    Route::PUT('compras-myperu-update/{id}', 'updateComprasMyPeru');

    Route::GET('compras-myperu-inscritos/{slug}', 'inscritosComprasMyPeru');
});

// REACTIVA SECTORES
Route::controller(ReactivaSectorTextilController::class)->group(function () {

    Route::GET('reactiva-calendar-events', 'eventsCalendarReactivaSectores');

    Route::POST('reactiva-store', 'storeReactiva');

    Route::PUT('reactiva-update/{id}', 'updateReactiva');

    Route::GET('reactiva-inscritos/{slug}', 'inscritosReactiva');
});

// PP093
Route::controller(Pp03Controller::class)->group(function () {

    Route::GET('eventos-pp093-list', 'eventosPP093List');

});

// event-pnte 🔒

Route::controller(ActividadPublicPnteController::class)->group(function () {

    Route::GET('actividad-detalle/{slug}', 'show');

    Route::GET('empresa/{ruc}', 'getByRuc');

    Route::GET('empresario/{dni}', 'getByDni');

    Route::POST('registrar', 'storeEmpresario');

    Route::GET('dots', 'getEventsDots');

    Route::GET('events-day', 'getEventsByDate');

    Route::POST('registro-cooperativas', 'storeEmpresarioCooperativa');

    Route::GET('cursos-cooperativas-ugseco', 'cursosCooperativasUgseco');

    Route::GET('asistencia-info/{slug}', 'asistenciaInfoCooperativa');

    Route::POST('validar-inscripcion-cooperativa', 'validarInscripcionCooperativa');

    Route::POST('marcar-asistencia-usuario-cooperativa', 'marcarAsistenciaUsuarioCooperativa');

    Route::GET('email-participacion-cooperativas-ugseco', 'emailParticipacionCooperativasUgseco');

    Route::GET('diagnostico-preguntas', 'diagnosticoPreguntasUgseco');

    Route::POST('diagnostico', 'storeDiagnosticoUgseco');

    Route::GET('data-event-count/{slug}', 'dataEventCountCooperativa');

    Route::GET('inscritos-feria-page/{slug}', 'inscritosFeriaPage');

    Route::POST('marcar-mi-asistencia/{slug}', 'marcarMiAsistencia');   // para compras & reactiva

    Route::GET('inscritos-ugseco', 'inscritosPorSlugPublicUgseco');
});

Route::controller(PnteTestController::class)->group(function () {

    Route::GET('pp093-get-public-test/{slug}', 'getPublicTest');

    Route::GET('pp093-get-public-test-end/{slug}', 'getPublicTestEnd');

    Route::POST('pp093-validate-mype-user', 'validatePublicTest');

    Route::GET('pp093-get-event-info/{slug}', 'getEventInfo');

    Route::POST('pp093-save-public-test', 'savePublicTest');    // PARA LA PRUEBA DE ENTRADA Y SALIDA

    Route::POST('i-want-my-certificate', 'iWantMyCertificate');

    Route::POST('check-asistencia', 'checkAsistencia');

});

Route::controller(ComprasPeruController::class)->group(function () {
    Route::POST('registro-empresario-compras-myperu', 'storeEmpresarioComprasMyPeru');

    Route::GET('cursos-compras-myperu', 'cursos');

    Route::GET('curso-detalle-compras-myperu/{slug}', 'detalle');

    Route::GET('curso-detalle-general/{slug}', 'detalleGeneral');

    Route::GET('email-participacion-compras-myperu', 'emailParticipacionComprasperu');

    Route::GET('compras-myperu-get-test/{slug}', 'getTestEntrada');

    Route::PUT('compras-myperu-save-test', 'saveTest');  // guardar las preguntas desde el Admin

    Route::GET('compras-myperu-test-end/{slug}', 'comprasMyPeruTestEnd');

    Route::POST('compras-myperu-test-end-responses', 'comprasMyPeruTestEndResponses');
});

Route::controller(ActividadesPublicUgsecoController::class)->group(function () {
    Route::GET('detalle-curso-cooperativas-ugseco/{slug}', 'detalleCursosCooperativasUgseco');
});

Route::controller(ReactivaSectorTextilController::class)->group(function () {

    Route::POST('reactiva-esta-inscrito-en-este-evento', 'estaInscritoEventoReactiva');    // ... Buscamos el DNI para el test de salida

    Route::POST('reactiva-respuestas-prueba-salida', 'respuestasReactivaPruebaSalida');

    Route::GET('calendar-reactiva-sectores-public', 'eventsCalendarReactivaSectoresPublic');

});

Route::controller(ComprasMyPeruController::class)->group(function () {

    Route::POST('compras-esta-inscrito-en-este-evento', 'estaInscritoEventoReactiva');    // ... Buscamos el DNI para el test de salida

    Route::POST('compras-respuestas-prueba-salida', 'respuestasReactivaPruebaSalida');

});

// event-pnte-public 🌍
