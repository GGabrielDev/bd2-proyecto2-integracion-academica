<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\DomainException;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Security\AuthUser;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;

/**
 * Shared PSR-7 helpers for JSON responses, body parsing, and parameter extraction.
 */
abstract class AbstractApiController
{
    /**
     * @param array<string, mixed> $payload
     */
    protected function json(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseJsonBody(Request $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            return $parsed;
        }

        $raw = trim((string) $request->getBody());
        if ($raw === '') {
            if (is_array($parsed)) {
                return $parsed;
            }
            throw new HttpBadRequestException($request, 'El cuerpo JSON de la petición está vacío.');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw $exception;
        }

        if (!is_array($decoded) || ($decoded === [] ? !str_starts_with($raw, '{') : array_is_list($decoded))) {
            throw new HttpBadRequestException($request, 'El cuerpo de la petición debe ser un objeto JSON.');
        }

        return $decoded;
    }

    protected function authUser(Request $request): ?AuthUser
    {
        $user = $request->getAttribute(AuthMiddleware::AUTH_USER_ATTRIBUTE);

        return $user instanceof AuthUser ? $user : null;
    }

    protected function queryString(Request $request, string $name, string $default = ''): string
    {
        $params = $request->getQueryParams();
        $val = $params[$name] ?? null;

        return is_scalar($val) ? trim((string) $val) : $default;
    }

    protected function queryNullableString(Request $request, string $name): ?string
    {
        $val = $this->queryString($request, $name, '');

        return $val === '' ? null : $val;
    }

    protected function queryInt(Request $request, string $name, int $default, int $min, int $max): int
    {
        $params = $request->getQueryParams();
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }

        $raw = $params[$name];
        if (!is_numeric($raw)) {
            throw AdaptationException::invalidStructure('api', 'invalid_query_param', sprintf('El parámetro "%s" debe ser entero.', $name));
        }

        $intVal = (int) $raw;
        if ($intVal < $min || $intVal > $max) {
            throw AdaptationException::invalidStructure(
                'api',
                'invalid_query_param',
                sprintf('El parámetro "%s" debe estar entre %d y %d.', $name, $min, $max),
            );
        }

        return $intVal;
    }

    protected function queryBool(Request $request, string $name, bool $default): bool
    {
        $params = $request->getQueryParams();
        if (!array_key_exists($name, $params) || $params[$name] === '') {
            return $default;
        }

        $parsed = filter_var($params[$name], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw AdaptationException::invalidStructure('api', 'invalid_query_param', sprintf('El parámetro "%s" debe ser booleano.', $name));
        }

        return $parsed;
    }

    /**
     * Converts repository InvalidArgumentException (whitelist/range checks) into clean HTTP 422 DomainException.
     */
    protected function wrapValidation(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $exception) {
            throw AdaptationException::invalidStructure('api', 'invalid_parameter', $exception->getMessage());
        }
    }

    protected function notFound(string $message, string $reason = 'not_found'): DomainException
    {
        return new class($message, $reason) extends DomainException {
            public function getHttpStatusHint(): int
            {
                return 404;
            }
        };
    }
}
