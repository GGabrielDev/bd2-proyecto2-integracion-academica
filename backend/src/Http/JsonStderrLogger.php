<?php

declare(strict_types=1);

namespace App\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Lightweight PSR-3 structured JSON logger targeting stderr or an injected stream.
 */
final class JsonStderrLogger extends AbstractLogger
{
    /** @var resource|null */
    private $stream;

    /**
     * @param resource|null $stream
     */
    public function __construct($stream = null)
    {
        $this->stream = is_resource($stream) ? $stream : null;
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $record = [
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

        $target = $this->stream ?? @fopen('php://stderr', 'wb');
        if (is_resource($target)) {
            @fwrite($target, $line);
            if ($this->stream === null) {
                @fclose($target);
            }
        }
    }
}
