<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\UseCases\ImportActaXmlUseCase;
use App\Application\UseCases\ProcessWebhookUseCase;
use App\Application\UseCases\SyncAllSourcesUseCase;
use App\Application\UseCases\SyncSourceUseCase;
use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;

/**
 * Handles source synchronization, push webhooks, XML acta import, and ingestion monitoring.
 */
final class IngestionController extends AbstractApiController
{
    public function __construct(
        private readonly SyncSourceUseCase $syncSourceUseCase,
        private readonly SyncAllSourcesUseCase $syncAllSourcesUseCase,
        private readonly ProcessWebhookUseCase $webhookUseCase,
        private readonly ImportActaXmlUseCase $importXmlUseCase,
        private readonly PdoAcademicQueryRepository $queryRepo,
    ) {
    }

    public function sincronizarFuente(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        $fuente = trim((string) ($body['fuente'] ?? ''));
        if ($fuente === '') {
            throw AdaptationException::missingRequiredFields('ingesta', ['fuente']);
        }

        $result = $this->syncSourceUseCase->execute($fuente, $body);

        return $this->json($response, $result, 200);
    }

    public function sincronizarTodo(Request $request, Response $response): Response
    {
        $rawBody = trim((string) $request->getBody());
        $options = $rawBody !== '' ? $this->parseJsonBody($request) : [];
        $result = $this->syncAllSourcesUseCase->execute($options);

        return $this->json($response, $result, 200);
    }

    /**
     * @param array<string, string> $args
     */
    public function webhook(Request $request, Response $response, array $args): Response
    {
        $fuente = trim((string) ($args['fuente'] ?? ''));
        $payload = $this->parseJsonBody($request);
        $result = $this->webhookUseCase->execute($fuente, $payload);

        $status = ($result['status'] ?? '') === 'dependencia_faltante' ? 202 : 200;

        return $this->json($response, $result, $status);
    }

    public function listarLotes(Request $request, Response $response): Response
    {
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $fuente = $this->queryNullableString($request, 'fuente');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->listIngestaLotes($limit, $offset, $fuente));

        return $this->json($response, [
            'total' => count($items),
            'limit' => $limit,
            'offset' => $offset,
            'items' => $items,
        ]);
    }

    public function listarEventos(Request $request, Response $response): Response
    {
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $loteIdParam = $this->queryNullableString($request, 'lote_id');
        $loteId = null;
        if ($loteIdParam !== null) {
            if (!ctype_digit($loteIdParam)) {
                throw AdaptationException::invalidStructure('ingesta_eventos', 'invalid_lote_id', 'lote_id debe ser entero.');
            }
            $loteId = (int) $loteIdParam;
        }
        $estado = $this->queryNullableString($request, 'estado');
        $entidadTipo = $this->queryNullableString($request, 'entidad_tipo');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->listIngestaEventos(
            $limit,
            $offset,
            $loteId,
            $estado,
            $entidadTipo,
        ));

        return $this->json($response, [
            'total' => count($items),
            'limit' => $limit,
            'offset' => $offset,
            'items' => $items,
        ]);
    }

    public function reporteOperativo(Request $request, Response $response): Response
    {
        $desde = $this->queryNullableString($request, 'desde');
        $fuente = $this->queryNullableString($request, 'fuente');
        $estado = $this->queryNullableString($request, 'estado');

        $items = $this->wrapValidation(fn (): array => $this->queryRepo->getReporteOperativoIngesta($desde, $fuente, $estado));

        return $this->json($response, [
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function importarActaXml(Request $request, Response $response): Response
    {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        $rawBody = (string) $request->getBody();

        if (str_contains($contentType, 'application/json')) {
            $json = $this->parseJsonBody($request);
            $xml = $json['xml'] ?? null;
            if (!is_string($xml) || trim($xml) === '') {
                throw new HttpBadRequestException($request, 'El campo JSON "xml" es obligatorio.');
            }
        } else {
            $xml = $rawBody;
            if (trim($xml) === '') {
                throw new HttpBadRequestException($request, 'El cuerpo XML de la petición está vacío.');
            }
        }

        $result = $this->importXmlUseCase->execute($xml);

        return $this->json($response, $result, 200);
    }
}
