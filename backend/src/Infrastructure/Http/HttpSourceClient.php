<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\Domain\Contract\HttpSourceResponse;
use App\Domain\Contract\SourceHttpClientInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Real HTTP/PSR-7 client backed by Guzzle for querying heterogeneous external sources.
 */
final class HttpSourceClient implements SourceHttpClientInterface
{
    private readonly ClientInterface $client;
    private readonly string $baseUrl;

    public function __construct(
        ?ClientInterface $client = null,
        string $baseUrl = '',
        private readonly float $timeoutSeconds = 10.0,
    ) {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->client = $client ?? new Client([
            'timeout' => $this->timeoutSeconds,
            'connect_timeout' => min(5.0, $this->timeoutSeconds),
            'http_errors' => false,
        ]);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     */
    public function fetch(string $url, array $headers = [], array $query = []): HttpSourceResponse
    {
        $resolvedUrl = $this->resolveUrl($url);

        try {
            $response = $this->client->request('GET', $resolvedUrl, [
                'headers' => array_merge(['Accept' => 'application/json, application/xml;q=0.9, */*;q=0.8'], $headers),
                'query' => $query,
                'http_errors' => false,
                'timeout' => $this->timeoutSeconds,
            ]);
        } catch (GuzzleException $exception) {
            throw new RuntimeException(
                sprintf('Error de transporte HTTP al consultar fuente externa (%s): %s', $resolvedUrl, $exception->getMessage()),
                0,
                $exception
            );
        }

        $rawHeaders = $response->getHeaders();
        $normalizedHeaders = [];
        foreach ($rawHeaders as $name => $values) {
            $normalizedHeaders[$name] = count($values) === 1 ? $values[0] : array_values($values);
        }

        return new HttpSourceResponse(
            statusCode: $response->getStatusCode(),
            headers: $normalizedHeaders,
            body: (string) $response->getBody(),
            contentType: $response->getHeaderLine('Content-Type'),
        );
    }

    private function resolveUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            throw new InvalidArgumentException('La URL de la fuente externa no puede estar vacía.');
        }

        if (preg_match('#^https?://#i', $trimmed) === 1) {
            return $trimmed;
        }

        if ($this->baseUrl === '') {
            throw new InvalidArgumentException(
                sprintf('No se definió baseUrl para resolver la ruta relativa "%s".', $trimmed)
            );
        }

        return $this->baseUrl . '/' . ltrim($trimmed, '/');
    }
}
