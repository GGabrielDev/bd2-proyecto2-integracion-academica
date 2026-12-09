<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\Transformers\KardexHtmlRenderer;
use App\Application\UseCases\ArchiveReportUseCase;
use App\Application\UseCases\ExportActaUseCase;
use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Exposes public catalog/aggregated endpoints and RBAC-protected nominal UNEG Kardex/export endpoints.
 */
final class AcademicController extends AbstractApiController
{
    public function __construct(
        private readonly PdoAcademicQueryRepository $queryRepo,
        private readonly ArchiveReportUseCase $reportUseCase,
        private readonly ExportActaUseCase $exportActaUseCase,
        private readonly KardexHtmlRenderer $kardexHtmlRenderer,
    ) {
    }

    public function catalogoUnidadesCurriculares(Request $request, Response $response): Response
    {
        $termino = $this->queryString($request, 'q');
        $tipoUnidad = $this->queryNullableString($request, 'tipo_unidad');
        $soloActivas = $this->queryBool($request, 'solo_activas', true);
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $sort = $this->queryString($request, 'sort', $termino !== '' ? 'relevancia_desc' : 'codigo_asc');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->searchCatalogoUnidadesCurriculares(
            $termino,
            $tipoUnidad,
            $soloActivas,
            $limit,
            $offset,
            $sort,
        ));

        return $this->json($response, [
            'total' => count($items),
            'limit' => $limit,
            'offset' => $offset,
            'items' => $items,
        ]);
    }

    public function catalogoLapsos(Request $request, Response $response): Response
    {
        $soloActivos = $this->queryBool($request, 'solo_activos', true);
        $items = $this->queryRepo->listPeriodosAcademicos($soloActivos);

        return $this->json($response, [
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function estadisticasCompetencias(Request $request, Response $response): Response
    {
        $periodo = $this->queryNullableString($request, 'periodo');
        $items = $this->queryRepo->getEstadisticasCompetenciasAgregado($periodo);

        return $this->json($response, [
            'periodo' => $periodo,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function estadisticasRendimientoEvaluaciones(Request $request, Response $response): Response
    {
        $periodo = $this->queryString($request, 'periodo', '2026-I');
        $asignatura = $this->queryNullableString($request, 'asignatura');
        $momento = $this->queryNullableString($request, 'momento');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->getRendimientoEvaluacionesAgregado(
            $periodo,
            $asignatura,
            $momento,
        ));

        return $this->json($response, [
            'periodo' => $periodo,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function kardexJson(Request $request, Response $response, array $args): Response
    {
        $cedula = trim((string) ($args['cedula'] ?? ''));
        $periodo = $this->queryNullableString($request, 'periodo');

        $kardex = $this->wrapValidation(fn (): ?array => $this->reportUseCase->buildCanonicalKardex($cedula, $periodo));
        if ($kardex === null) {
            throw $this->notFound(sprintf('Estudiante con cédula "%s" no encontrado.', $cedula), 'student_not_found');
        }

        return $this->json($response, $kardex);
    }

    /**
     * @param array<string, string> $args
     */
    public function kardexHtml(Request $request, Response $response, array $args): Response
    {
        $cedula = trim((string) ($args['cedula'] ?? ''));
        $periodo = $this->queryNullableString($request, 'periodo');

        $kardex = $this->wrapValidation(fn (): ?array => $this->reportUseCase->buildCanonicalKardex($cedula, $periodo));
        if ($kardex === null) {
            throw $this->notFound(sprintf('Estudiante con cédula "%s" no encontrado.', $cedula), 'student_not_found');
        }

        $html = $this->kardexHtmlRenderer->render($kardex);
        $response->getBody()->write($html);

        foreach ($this->kardexHtmlRenderer->securityHeaders() as $header => $value) {
            $response = $response->withHeader($header, $value);
        }

        return $response->withStatus(200);
    }

    public function consultaBeneficios(Request $request, Response $response): Response
    {
        $tipo = $this->queryString($request, 'tipo');
        if ($tipo === '') {
            throw AdaptationException::missingRequiredFields('consulta_beneficios', ['tipo']);
        }

        $sede = $this->queryNullableString($request, 'sede');
        $estado = $this->queryString($request, 'estado', 'activo');
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $sort = $this->queryString($request, 'sort', 'apellidos_asc');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->findEstudiantesByBeneficio(
            $tipo,
            $sede,
            $estado,
            $limit,
            $offset,
            $sort,
        ));

        return $this->json($response, [
            'tipo_beneficio' => $tipo,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function consultaCompetencias(Request $request, Response $response): Response
    {
        $periodo = $this->queryString($request, 'periodo', '2026-I');
        $competencia = $this->queryString($request, 'competencia');
        if ($competencia === '') {
            throw AdaptationException::missingRequiredFields('consulta_competencias', ['competencia']);
        }

        $modalidad = $this->queryNullableString($request, 'modalidad');
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $sort = $this->queryString($request, 'sort', 'nota_desc');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->findCalificacionesByCompetencia(
            $periodo,
            $competencia,
            $modalidad,
            $limit,
            $offset,
            $sort,
        ));

        return $this->json($response, [
            'periodo' => $periodo,
            'competencia' => $competencia,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function calificacionHistorial(Request $request, Response $response, array $args): Response
    {
        $rawId = $args['id'] ?? '';
        if (!ctype_digit((string) $rawId) || (int) $rawId < 1) {
            throw AdaptationException::invalidStructure('calificacion_historial', 'invalid_id', 'El identificador de calificación debe ser entero positivo.');
        }

        $items = $this->queryRepo->findCalificacionHistorial((int) $rawId);

        return $this->json($response, [
            'calificacion_id' => (int) $rawId,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function exportActa(Request $request, Response $response): Response
    {
        $asignatura = $this->queryString($request, 'asignatura');
        $lapso = $this->queryString($request, 'lapso');
        $format = $this->queryString($request, 'format', 'json');

        if ($asignatura === '' || $lapso === '') {
            throw AdaptationException::missingRequiredFields('export_acta', ['asignatura', 'lapso']);
        }

        $result = $this->exportActaUseCase->execute($asignatura, $lapso, $format);
        $response->getBody()->write($result['content']);

        foreach ($result['headers'] as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response->withStatus(200);
    }
}
