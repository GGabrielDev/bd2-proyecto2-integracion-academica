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
 * S3-compatible decoupled archive storage driver using AWS Signature V4 over Guzzle HTTP.
 */
final class S3CompatibleArchiveStorage implements ArchiveStorageInterface
{
    public const DRIVER = 's3_compatible';

    private readonly string $endpoint;
    private readonly string $bucket;
    private readonly string $region;
    private readonly string $accessKey;
    private readonly string $secretKey;
    private readonly ClientInterface $httpClient;

    /** @var array<string, string> */
    private array $checksumCache = [];

    public function __construct(
        string $endpoint,
        string $bucket,
        string $region,
        string $accessKey,
        string $secretKey,
        ?ClientInterface $httpClient = null,
        private readonly ArchiveContentGuard $guard = new ArchiveContentGuard(),
    ) {
        $this->endpoint = $this->guard->assertValidHttpUrl($endpoint, self::DRIVER, 'endpoint S3');
        $this->bucket = $this->requireNonEmpty($bucket, 'bucket');
        $this->region = $this->requireNonEmpty($region, 'region');
        $this->accessKey = $this->requireNonEmpty($accessKey, 'access_key');
        $this->secretKey = $this->requireNonEmpty($secretKey, 'secret_key');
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

        $response = $this->sendSignedRequest(
            method: 'PUT',
            url: $this->objectUrl($safeKey),
            body: $contents,
            extraHeaders: [
                'Content-Type' => $metadata->mimeType,
                'Content-Length' => (string) $metadata->sizeBytes,
                'x-amz-meta-checksum-sha256' => $metadata->checksumSha256,
                'x-amz-checksum-sha256' => base64_encode(hash('sha256', $contents, true)),
            ],
            storageKey: $safeKey,
        );

        if (!in_array($response->getStatusCode(), [200, 201, 204], true)) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('S3 PUT falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        $this->checksumCache[$safeKey] = $metadata->checksumSha256;

        return $metadata;
    }

    public function get(string $storageKey): string
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendSignedRequest(
            method: 'GET',
            url: $this->objectUrl($safeKey),
            body: '',
            extraHeaders: [],
            storageKey: $safeKey,
        );

        if ($response->getStatusCode() !== 200) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('S3 GET falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        $body = (string) $response->getBody();
        $this->verifyReadIntegrity($response, $body, $safeKey);

        return $body;
    }

    public function exists(string $storageKey): bool
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendSignedRequest(
            method: 'HEAD',
            url: $this->objectUrl($safeKey),
            body: '',
            extraHeaders: [],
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
            sprintf('S3 HEAD falló con código HTTP %d.', $status),
        );
    }

    public function delete(string $storageKey): void
    {
        $safeKey = $this->guard->assertValidStorageKey($storageKey, self::DRIVER);

        $response = $this->sendSignedRequest(
            method: 'DELETE',
            url: $this->objectUrl($safeKey),
            body: '',
            extraHeaders: [],
            storageKey: $safeKey,
        );

        if (!in_array($response->getStatusCode(), [200, 204, 404], true)) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $safeKey,
                sprintf('S3 DELETE falló con código HTTP %d.', $response->getStatusCode()),
            );
        }

        unset($this->checksumCache[$safeKey]);
    }

    public function healthCheck(): bool
    {
        try {
            $response = $this->sendSignedRequest(
                method: 'HEAD',
                url: $this->bucketUrl(),
                body: '',
                extraHeaders: [],
                storageKey: $this->bucket,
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

        $metaSha256 = trim($response->getHeaderLine('x-amz-meta-checksum-sha256'));
        if ($metaSha256 !== '') {
            $this->guard->assertChecksumEquals($body, $metaSha256, self::DRIVER, $safeKey);

            return;
        }

        $amzSha256 = trim($response->getHeaderLine('x-amz-checksum-sha256'));
        if ($amzSha256 !== '') {
            $decoded = base64_decode($amzSha256, true);
            $expectedHex = ($decoded !== false && strlen($decoded) === 32) ? bin2hex($decoded) : $amzSha256;
            $this->guard->assertChecksumEquals($body, $expectedHex, self::DRIVER, $safeKey);

            return;
        }

        if (isset($this->checksumCache[$safeKey])) {
            $this->guard->assertChecksumEquals($body, $this->checksumCache[$safeKey], self::DRIVER, $safeKey);
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    private function sendSignedRequest(
        string $method,
        string $url,
        string $body,
        array $extraHeaders,
        string $storageKey,
    ): ResponseInterface {
        $headers = $this->signRequest($method, $url, $body, $extraHeaders);

        try {
            return $this->httpClient->request($method, $url, [
                'headers' => $headers,
                'body' => $body,
                'http_errors' => false,
            ]);
        } catch (Throwable $exception) {
            throw StorageException::ioFailure(
                self::DRIVER,
                $storageKey,
                'Error de comunicación HTTP con endpoint S3 compatible.',
                $exception,
            );
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return array<string, string>
     */
    private function signRequest(string $method, string $url, string $body, array $extraHeaders): array
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
        $canonicalUri = (string) ($parts['path'] ?? '/');
        $canonicalQuery = (string) ($parts['query'] ?? '');

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = substr($amzDate, 0, 8);
        $payloadHash = hash('sha256', $body);

        $headersToSign = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];

        $finalHeaders = $extraHeaders;
        $finalHeaders['Host'] = $host;
        $finalHeaders['x-amz-content-sha256'] = $payloadHash;
        $finalHeaders['x-amz-date'] = $amzDate;

        foreach ($extraHeaders as $name => $value) {
            $lower = strtolower($name);
            if ($lower === 'content-type' || str_starts_with($lower, 'x-amz-')) {
                $headersToSign[$lower] = trim($value);
            }
        }

        ksort($headersToSign);
        $canonicalHeaders = '';
        foreach ($headersToSign as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaders = implode(';', array_keys($headersToSign));

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = sprintf('%s/%s/s3/aws4_request', $dateStamp, $this->region);
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $finalHeaders['Authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->accessKey,
            $scope,
            $signedHeaders,
            $signature,
        );

        return $finalHeaders;
    }

    private function bucketUrl(): string
    {
        return $this->endpoint . '/' . rawurlencode($this->bucket);
    }

    private function objectUrl(string $safeKey): string
    {
        $encodedSegments = array_map('rawurlencode', explode('/', $safeKey));

        return $this->bucketUrl() . '/' . implode('/', $encodedSegments);
    }

    private function requireNonEmpty(string $value, string $field): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw StorageException::invalidConfiguration(
                self::DRIVER,
                sprintf('El parámetro requerido "%s" de S3 no puede estar vacío.', $field),
            );
        }

        return $trimmed;
    }
}
