<?php

declare(strict_types=1);

namespace Tests\Smoke;

use RuntimeException;

/**
 * Dependency-free HTTP/HTTPS client for Level-3 post-deploy Smoke Tests (<30s).
 * Uses PHP stream wrappers so it runs identically inside the api container or on a host CLI.
 */
final class SmokeHttpClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly float $timeoutSeconds = 6.0,
        private readonly bool $insecureTls = false,
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    public function request(
        string $method,
        string $path,
        ?string $body = null,
        array $headers = [],
        bool $useCookies = true,
    ): array {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');

        $headerLines = ['User-Agent: uneg-hub-smoke/1.0'];
        foreach ($headers as $name => $value) {
            $headerLines[] = sprintf('%s: %s', $name, $value);
        }

        if ($useCookies && $this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $cookieName => $cookieValue) {
                $pairs[] = $cookieName . '=' . $cookieValue;
            }
            $headerLines[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $httpOptions = [
            'method' => strtoupper($method),
            'header' => implode("\r\n", $headerLines) . "\r\n",
            'timeout' => $this->timeoutSeconds,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => '1.1',
        ];

        if ($body !== null) {
            $httpOptions['content'] = $body;
        }

        $contextOptions = ['http' => $httpOptions];
        if (str_starts_with(strtolower($url), 'https://')) {
            $contextOptions['ssl'] = [
                'verify_peer' => !$this->insecureTls,
                'verify_peer_name' => !$this->insecureTls,
            ];
        }

        $context = stream_context_create($contextOptions);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            $err = error_get_last();
            throw new RuntimeException(sprintf(
                'Error de conexión HTTP hacia %s %s: %s',
                $method,
                $url,
                $err['message'] ?? 'error desconocido'
            ));
        }

        $meta = stream_get_meta_data($stream);
        $rawBody = stream_get_contents($stream);
        fclose($stream);

        if ($rawBody === false) {
            throw new RuntimeException(sprintf('No se pudo leer el cuerpo de respuesta de %s %s.', $method, $url));
        }

        $wrapperData = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        $parsed = $this->parseHeaders($wrapperData);

        if ($useCookies) {
            $this->captureSetCookies($parsed['headers']['set-cookie'] ?? []);
        }

        return [
            'status' => $parsed['status'],
            'headers' => $parsed['headers'],
            'body' => $rawBody,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    public function postJson(string $path, array $payload, array $headers = [], bool $useCookies = true): array
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept'] = 'application/json';

        $body = $payload === []
            ? '{}'
            : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $this->request(
            'POST',
            $path,
            $body,
            $headers,
            $useCookies
        );
    }

    public function clearCookies(): void
    {
        $this->cookies = [];
    }

    /**
     * @param array<string, list<string>> $headers
     */
    public static function firstHeader(array $headers, string $name): string
    {
        $key = strtolower($name);

        return $headers[$key][0] ?? '';
    }

    /**
     * @param list<mixed> $rawLines
     * @return array{status: int, headers: array<string, list<string>>}
     */
    private function parseHeaders(array $rawLines): array
    {
        $status = 0;
        $headers = [];

        foreach ($rawLines as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $match) === 1) {
                $status = (int) $match[1];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            $headers[$name][] = $value;
        }

        return [
            'status' => $status,
            'headers' => $headers,
        ];
    }

    /**
     * @param list<string> $setCookieHeaders
     */
    private function captureSetCookies(array $setCookieHeaders): void
    {
        foreach ($setCookieHeaders as $header) {
            $firstSemi = strpos($header, ';');
            $cookiePair = $firstSemi === false ? $header : substr($header, 0, $firstSemi);
            $eqPos = strpos($cookiePair, '=');
            if ($eqPos === false) {
                continue;
            }
            $name = trim(substr($cookiePair, 0, $eqPos));
            $value = trim(substr($cookiePair, $eqPos + 1));
            if ($name !== '') {
                $this->cookies[$name] = $value;
            }
        }
    }
}
