<?php

declare(strict_types=1);

namespace App\Domain\Contract;

/**
 * Port for querying heterogeneous external university APIs without coupling to Guzzle/HTTP clients.
 */
interface SourceHttpClientInterface
{
    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     */
    public function fetch(string $url, array $headers = [], array $query = []): HttpSourceResponse;
}
