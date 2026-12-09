<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\StoredArchive;
use App\Domain\Exception\StorageException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Remote HTTP decoupled archive storage driver authenticating with Bearer tokens resolved from .env.
 */
final class RemoteHttpArchiveStorage implements ArchiveStorageInterface
{
    public const DRIVER = 'remote_http';

    private readonly string $baseUrl;
    private readonly string $bearerToken;
    private readonly ClientInterface $httpClient;

    /** @var array<string, string> */
    private array $checksumCache = [];

    public function __construct(
        string $baseUrl,
        string $bearerToken,
        ?ClientInterface $httpClient = null,
        private readonly ArchiveContentGuard $guard = new ArchiveContentGuard(),
    ) {
        $this->baseUrl = $this->guard->assertValidHttpUrl($baseUrl, self::DRIVER, 'remote_http');
        $this->bearerToken = $this->requireNonEmptyToken($bearerToken);
        $this->httpClient = $httpClient ?? new Client([
            'timeout' => 10.0,
            'connect_timeout' => 5.0,
            'http_errors' => false,
        ]);
    }

    public function put(string $storageKey, string $contents, string $expectedMimeType): StoredArchive
    {
        $metadata = $this->guard->verifyAndBuildMetadata($storageKey, $contents, $expectedMimeType, self::DRIVER);
        $safeKey = $metadata->storageKey;

        $response = $this->sendAuthorizedRequest(
            method: 'PUT',
            url: $this->objectUrl($safeKey),
            options: [
                'headers' => [
                    'Content-Type' => $metadata->mimeType,
                    'Content-Length' => (string) $metadata->sizeBytes,
                    'X-Checksum-SHA256' => $metadata->checksumSha256,
                ],
                'body' => $contents,
            ],
            storageKey: $safeKey,
        );

        if (!in_array($response->getStatusCode(), [200, 201, 204], true)) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('Remote HTTP PUT falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        $echoedChecksum = trim($response->getHeaderLine('X-Checksum-SHA256'));
        if ($echoedChecksum !== '') {
            $this->guard->assertChecksumEquals($contents, $echoedChecksum, self::DRIVER, $safeKey);
        }

        $this->checksumCache[$safeKey] = $metadata->checksumSha256;

        return $metadata;
    }

    public function get(string $storageKey): string
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendAuthorizedRequest(
            method: 'GET',
            url: $this->objectUrl($safeKey),
            options: [],
            storageKey: $safeKey,
        );

        if ($response->getStatusCode() !== 200) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('Remote HTTP GET falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        $body = (string) $response->getBody();
        $this->verifyReadIntegrity($response, $body, $safeKey);

        return $body;
    }

    public function exists(string $storageKey): bool
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendAuthorizedRequest(
            method: 'HEAD',
            url: $this->objectUrl($safeKey),
            options: [],
            storageKey: $safeKey,
        );

        $status = $response->getStatusCode();
        if ($status === 200) {
            return true;
        }
        if ($status === 404) {
            return false;
        }

        throw StorageException::ioFailure(
            self::DRIVER,
            $safeKey,
            sprintf('Remote HTTP HEAD falló con código HTTP %d.', $status),
        );
    }

    public function delete(string $storageKey): void
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendAuthorizedRequest(
            method: 'DELETE',
            url: $this->objectUrl($safeKey),
            options: [],
            storageKey: $safeKey,
        );

        if (!in_array($response->getStatusCode(), [200, 204, 404], true)) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('Remote HTTP DELETE falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        unset($this->checksumCache[$safeKey]);
    }

    public function healthCheck(): bool
    {
        try {
            $response = $this->sendAuthorizedRequest(
                method: 'GET',
                url: $this->baseUrl . '/health',
                options: [],
                storageKey: 'health',
            );

            $status = $response->getStatusCode();

            return $status >= 200 && $status < 300;
        } catch (Throwable) {
            return false;
        }
    }

    private function verifyReadIntegrity(ResponseInterface $response, string $body, string $safeKey): void
    {
        $contentLength = $response->getHeaderLine('Content-Length');
        if ($contentLength !== '' && ctype_digit($contentLength) && strlen($body) !== (int) $contentLength) {
            throw StorageException::checksumMismatch(self::DRIVER, $safeKey);
        }

        $headerChecksum = trim($response->getHeaderLine('X-Checksum-SHA256'));
        if ($headerChecksum === '') {
            $headerChecksum = trim($response->getHeaderLine('X-Archive-Sha256'));
        }

        if ($headerChecksum !== '') {
            $this->guard->assertChecksumEquals($body, $headerChecksum, self::DRIVER, $safeKey);

            return;
        }

        if (isset($this->checksumCache[$safeKey])) {
            $this->guard->assertChecksumEquals($body, $this->checksumCache[$safeKey], self::DRIVER, $safeKey);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function sendAuthorizedRequest(
        string $method,
        string $url,
        array $options,
        string $storageKey,
    ): ResponseInterface {
        $existingHeaders = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $options['headers'] = array_merge($existingHeaders, [
            'Authorization' => 'Bearer ' . $this->bearerToken,
        ]);
        $options['http_errors'] = false;

        try {
            return $this->httpClient->request($method, $url, $options);
        } catch (Throwable $exception) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $storageKey,
                'Error de comunicación con servidor remoto de archivos.',
                $exception,
            );
        }
    }

    private function objectUrl(string $safeKey): string
    {
        $encodedSegments = array_map('rawurlencode', explode('/', $safeKey));

        return $this->baseUrl . '/archives/' . implode('/', $encodedSegments);
    }

    private function requireNonEmptyToken(string $token): string
    {
        $trimmed = trim($token);
        if ($trimmed === '') {
            throw StorageException::invalidConfiguration(
                self::DRIVER,
                'El token Bearer para remote_http no puede estar vacío.',
            );
        }

        return $trimmed;
    }
}
