<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\DomainException;
use App\Domain\Exception\StorageException;
use App\Domain\Exception\XmlSecurityException;
use JsonException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Slim\Exception\HttpException;
use Slim\Interfaces\ErrorHandlerInterface;
use Throwable;

/**
 * Uniform JSON error handler enforcing structured logging and production sanitization.
 */
final class ErrorHandler implements ErrorHandlerInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly LoggerInterface $logger,
        private readonly bool $productionMode = true,
    ) {
    }

    public function __invoke(
        ServerRequestInterface $request,
        Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails,
    ): ResponseInterface {
        $correlationId = $this->generateCorrelationId();
        [$status, $publicMessage, $publicDetails] = $this->mapException($exception, $correlationId, $displayErrorDetails);

        if ($logErrors) {
            $this->writeStructuredLog($request, $exception, $status, $correlationId, $logErrorDetails);
        }

        $payload = [
            'error' => true,
            'status' => $status,
            'message' => $publicMessage,
            'details' => $publicDetails,
        ];

        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, mixed>}
     */
    private function mapException(Throwable $exception, string $correlationId, bool $displayErrorDetails): array
    {
        if ($exception instanceof StorageException) {
            return $this->sanitizeInternalFailure($exception, $correlationId, 'Error interno de almacenamiento.', $displayErrorDetails);
        }

        if ($exception instanceof AdaptationException || $exception instanceof XmlSecurityException) {
            $status = $exception->getHttpStatusHint();
            $details = array_merge($exception->getDetails(), ['correlation_id' => $correlationId]);

            return [$status, $exception->getMessage(), $details];
        }

        if ($exception instanceof DomainException) {
            $details = array_merge($exception->getDetails(), ['correlation_id' => $correlationId]);

            return [$exception->getHttpStatusHint(), $exception->getMessage(), $details];
        }

        if ($exception instanceof JsonException) {
            return [
                400,
                'JSON malformado en el cuerpo de la petición.',
                ['reason' => 'invalid_json', 'correlation_id' => $correlationId],
            ];
        }

        if ($exception instanceof HttpException) {
            $code = (int) $exception->getCode();
            $status = ($code >= 400 && $code < 600) ? $code : 400;

            return [
                $status,
                $exception->getMessage() !== '' ? $exception->getMessage() : $exception->getTitle(),
                ['correlation_id' => $correlationId],
            ];
        }

        return $this->sanitizeInternalFailure($exception, $correlationId, 'Error interno del servidor.', $displayErrorDetails);
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, mixed>}
     */
    private function sanitizeInternalFailure(
        Throwable $exception,
        string $correlationId,
        string $safeMessage,
        bool $displayErrorDetails,
    ): array {
        if ($this->productionMode || !$displayErrorDetails) {
            return [
                500,
                $safeMessage,
                ['correlation_id' => $correlationId],
            ];
        }

        return [
            500,
            $exception->getMessage() !== '' ? $exception->getMessage() : $safeMessage,
            [
                'correlation_id' => $correlationId,
                'exception' => $exception::class,
            ],
        ];
    }

    private function writeStructuredLog(
        ServerRequestInterface $request,
        Throwable $exception,
        int $status,
        string $correlationId,
        bool $logErrorDetails,
    ): void {
        $context = [
            'correlation_id' => $correlationId,
            'status' => $status,
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'exception_class' => $exception::class,
        ];

        if ($logErrorDetails) {
            $context['exception_message'] = $exception->getMessage();
            if ($exception instanceof DomainException) {
                $context['domain_details'] = $exception->getDetails();
            }
        }

        $logMessage = sprintf('[HTTP %d] %s %s', $status, $request->getMethod(), $request->getUri()->getPath());

        if ($status >= 500) {
            $this->logger->error($logMessage, $context);
            return;
        }

        $this->logger->warning($logMessage, $context);
    }

    private function generateCorrelationId(): string
    {
        return bin2hex(random_bytes(8));
    }
}
