<?php

declare(strict_types=1);

namespace App\MockSources;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared HTTP response and query-flag helper for MockSources handlers.
 */
final class MockHttpResponder
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function json(ResponseInterface $response, array $payload, int $status = 200): ResponseInterface
    {
        $response->getBody()->write(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public static function xml(ResponseInterface $response, string $xmlContent, int $status = 200): ResponseInterface
    {
        $response->getBody()->write($xmlContent);

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function errorJson(
        ResponseInterface $response,
        int $status,
        string $message,
        array $details = [],
    ): ResponseInterface {
        return self::json($response, [
            'error' => true,
            'status' => $status,
            'message' => $message,
            'details' => $details,
        ], $status);
    }

    /**
     * Resolves a boolean simulation flag giving priority to explicit query param over stored live config.
     */
    public static function resolveFlag(ServerRequestInterface $request, string $paramName, bool $storedDefault): bool
    {
        $queryParams = $request->getQueryParams();
        if (!array_key_exists($paramName, $queryParams)) {
            return $storedDefault;
        }

        $raw = strtolower(trim((string) $queryParams[$paramName]));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Parses a JSON object body from a PSR-7 request safely.
     *
     * @return array<string, mixed>
     */
    public static function parseJsonObjectBody(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = trim((string) $request->getBody());
        if ($raw === '') {
            throw new InvalidArgumentException('El cuerpo JSON no puede estar vacío.');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('JSON malformado en /api/v1/mock/config.', 400, $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('El cuerpo de /api/v1/mock/config debe ser un objeto JSON.');
        }

        return $decoded;
    }
}
