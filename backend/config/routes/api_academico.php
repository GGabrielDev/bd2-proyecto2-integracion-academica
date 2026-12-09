<?php

declare(strict_types=1);

use App\Http\Controllers\AcademicController;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * UNEG academic routes: public catalog & aggregated analytics vs RBAC-protected nominal queries & exports.
 */
return static function (App $app): void {
    $container = $app->getContainer();

    // Public catalog and non-nominal aggregated analytics (no login required)
    $app->get('/api/v1/academico/catalogo/unidades-curriculares', [AcademicController::class, 'catalogoUnidadesCurriculares']);
    $app->get('/api/v1/academico/catalogo/lapsos', [AcademicController::class, 'catalogoLapsos']);
    $app->get('/api/v1/academico/estadisticas/competencias', [AcademicController::class, 'estadisticasCompetencias']);
    $app->get('/api/v1/academico/estadisticas/rendimiento-evaluaciones', [AcademicController::class, 'estadisticasRendimientoEvaluaciones']);

    // Nominal student queries, Kardex by cedula, history, and acta exports (requires consulta+)
    $protected = $app->group('/api/v1', function (RouteCollectorProxy $group): void {
        $group->get('/academico/estudiantes/{cedula}/kardex', [AcademicController::class, 'kardexJson']);
        $group->get('/academico/estudiantes/{cedula}/kardex.html', [AcademicController::class, 'kardexHtml']);
        $group->get('/academico/consultas/beneficios', [AcademicController::class, 'consultaBeneficios']);
        $group->get('/academico/consultas/competencias', [AcademicController::class, 'consultaCompetencias']);
        $group->get('/academico/calificaciones/{id}/historial', [AcademicController::class, 'calificacionHistorial']);
        $group->get('/export/acta', [AcademicController::class, 'exportActa']);
    });

    if ($container !== null && $container->has('guard.rbac.consulta')) {
        $protected->add($container->get('guard.rbac.consulta'));
    }
};
