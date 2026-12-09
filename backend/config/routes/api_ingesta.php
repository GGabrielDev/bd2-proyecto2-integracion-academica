<?php

declare(strict_types=1);

use App\Http\Controllers\IngestionController;
use App\Http\Controllers\ReportController;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Ingestion orchestration, batch/event monitoring, XML import, and archived reports (operador_integracion+).
 */
return static function (App $app): void {
    $container = $app->getContainer();

    $group = $app->group('/api/v1', function (RouteCollectorProxy $proxy): void {
        $proxy->post('/ingesta/sincronizar', [IngestionController::class, 'sincronizarFuente']);
        $proxy->post('/ingesta/sincronizar-todo', [IngestionController::class, 'sincronizarTodo']);
        $proxy->post('/ingesta/webhook/{fuente}', [IngestionController::class, 'webhook']);
        $proxy->get('/ingesta/lotes', [IngestionController::class, 'listarLotes']);
        $proxy->get('/ingesta/eventos', [IngestionController::class, 'listarEventos']);
        $proxy->get('/ingesta/reporte-operativo', [IngestionController::class, 'reporteOperativo']);
        $proxy->post('/import/acta-xml', [IngestionController::class, 'importarActaXml']);

        $proxy->post('/reportes/archivar', [ReportController::class, 'archivar']);
        $proxy->get('/reportes', [ReportController::class, 'listar']);
        $proxy->get('/reportes/{uuid}/descargar', [ReportController::class, 'descargar']);
    });

    if ($container !== null && $container->has('guard.rbac.operador_integracion')) {
        $group->add($container->get('guard.rbac.operador_integracion'));
    }
};
