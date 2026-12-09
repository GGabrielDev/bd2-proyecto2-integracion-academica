<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\UseCases\ArchiveReportUseCase;
use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Persistence\PdoAdminRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Handles archival and verified retrieval of UNEG reports via ArchiveStorageInterface.
 */
final class ReportController extends AbstractApiController
{
    public function __construct(
        private readonly ArchiveReportUseCase $archiveReportUseCase,
        private readonly PdoAdminRepository $adminRepo,
    ) {
    }

    public function archivar(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        $tipo = trim((string) ($body['tipo_reporte'] ?? ''));
        $formato = trim((string) ($body['formato'] ?? 'json'));
        $parametros = is_array($body['parametros'] ?? null) ? $body['parametros'] : [];

        if ($tipo === '') {
            throw AdaptationException::missingRequiredFields('reportes', ['tipo_reporte']);
        }

        $user = $this->authUser($request);
        $archived = $this->archiveReportUseCase->archive($tipo, $formato, $parametros, $user?->id);

        return $this->json($response, $archived, 201);
    }

    public function listar(Request $request, Response $response): Response
    {
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $tipo = $this->queryNullableString($request, 'tipo_reporte');

        $items = $this->wrapValidation(fn (): array => $this->adminRepo->listReportesArchivados($limit, $offset, $tipo));

        return $this->json($response, [
            'total' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function descargar(Request $request, Response $response, array $args): Response
    {
        $uuid = trim((string) ($args['uuid'] ?? ''));
        $result = $this->archiveReportUseCase->download($uuid);
        $report = $result['report'];

        $ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) $report['formato'])) ?: 'bin';
        $safeUuid = preg_replace('/[^a-zA-Z0-9_-]/', '', $uuid) ?: 'reporte';
        $filename = sprintf('reporte-%s.%s', $safeUuid, $ext);

        $response->getBody()->write($result['content']);

        return $response
            ->withStatus(200)
            ->withHeader('Content-Type', (string) $report['mime_type'])
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $filename))
            ->withHeader('X-Checksum-Sha256', (string) $report['checksum_sha256']);
    }
}
