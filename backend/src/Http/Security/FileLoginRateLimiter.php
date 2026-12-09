<?php

declare(strict_types=1);

namespace App\Http\Security;

use Closure;
use RuntimeException;

/**
 * File-backed sliding-window login failure rate limiter using flock() so state
 * persists across PHP-FPM requests and worker processes.
 */
final class FileLoginRateLimiter implements LoginRateLimiterInterface
{
    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly string $storageDir,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 300,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function isBlocked(string $key): bool
    {
        return count($this->readActiveTimestamps($key)) >= $this->maxAttempts;
    }

    public function remainingAttempts(string $key): int
    {
        $used = count($this->readActiveTimestamps($key));

        return max(0, $this->maxAttempts - $used);
    }

    public function retryAfterSeconds(string $key): int
    {
        $attempts = $this->readActiveTimestamps($key);
        if (count($attempts) < $this->maxAttempts) {
            return 0;
        }

        $expiresAt = $attempts[0] + $this->windowSeconds;

        return max(1, $expiresAt - ($this->clock)());
    }

    public function recordFailure(string $key): int
    {
        return $this->withLockedFile($key, function (array $attempts): array {
            $attempts[] = ($this->clock)();

            return $attempts;
        });
    }

    public function reset(string $key): void
    {
        $path = $this->filePath($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * @return list<int>
     */
    private function readActiveTimestamps(string $key): array
    {
        $path = $this->filePath($key);
        if (!is_file($path)) {
            return [];
        }

        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            return [];
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                return [];
            }

            $attempts = $this->pruneExpired($this->readFromHandle($handle));
            flock($handle, LOCK_UN);

            return $attempts;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param callable(list<int>): list<int> $mutator
     */
    private function withLockedFile(string $key, callable $mutator): int
    {
        $this->ensureDirectory();
        $path = $this->filePath($key);
        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException(sprintf('No se pudo abrir archivo de rate limit en "%s".', $path));
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('No se pudo adquirir bloqueo exclusivo para rate limit.');
            }

            $attempts = $this->pruneExpired($this->readFromHandle($handle));
            $updated = $this->pruneExpired($mutator($attempts));

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($updated, JSON_THROW_ON_ERROR));
            fflush($handle);
            flock($handle, LOCK_UN);

            return count($updated);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @return list<int>
     */
    private function readFromHandle($handle): array
    {
        rewind($handle);
        $raw = stream_get_contents($handle);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $timestamps = [];
        foreach ($decoded as $item) {
            if (is_int($item)) {
                $timestamps[] = $item;
            }
        }

        return $timestamps;
    }

    /**
     * @param list<int> $attempts
     * @return list<int>
     */
    private function pruneExpired(array $attempts): array
    {
        $cutoff = ($this->clock)() - $this->windowSeconds;

        return array_values(
            array_filter(
                $attempts,
                static fn (int $timestamp): bool => $timestamp > $cutoff
            )
        );
    }

    private function filePath(string $key): string
    {
        return rtrim($this->storageDir, '/\\') . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0750, true) && !is_dir($this->storageDir)) {
            throw new RuntimeException(sprintf('No se pudo crear el directorio de rate limit "%s".', $this->storageDir));
        }
    }
}
