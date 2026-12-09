<?php

declare(strict_types=1);

namespace App\Http\Security;

use Closure;

/**
 * Sliding-window login failure rate limiter for /api/v1/auth/login protection.
 */
final class InMemoryLoginRateLimiter implements LoginRateLimiterInterface
{
    /** @var array<string, list<int>> */
    private array $failures = [];

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 300,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function isBlocked(string $key): bool
    {
        $this->pruneExpired($key);

        return count($this->failures[$key] ?? []) >= $this->maxAttempts;
    }

    public function remainingAttempts(string $key): int
    {
        $this->pruneExpired($key);
        $used = count($this->failures[$key] ?? []);

        return max(0, $this->maxAttempts - $used);
    }

    public function retryAfterSeconds(string $key): int
    {
        $this->pruneExpired($key);
        $attempts = $this->failures[$key] ?? [];
        if (count($attempts) < $this->maxAttempts) {
            return 0;
        }

        $oldest = $attempts[0];
        $expiresAt = $oldest + $this->windowSeconds;

        return max(1, $expiresAt - ($this->clock)());
    }

    public function recordFailure(string $key): int
    {
        $this->pruneExpired($key);
        $this->failures[$key][] = ($this->clock)();

        return count($this->failures[$key]);
    }

    public function reset(string $key): void
    {
        unset($this->failures[$key]);
    }

    private function pruneExpired(string $key): void
    {
        if (!isset($this->failures[$key])) {
            return;
        }

        $cutoff = ($this->clock)() - $this->windowSeconds;
        $active = array_values(
            array_filter(
                $this->failures[$key],
                static fn (int $timestamp): bool => $timestamp > $cutoff
            )
        );

        if ($active === []) {
            unset($this->failures[$key]);
            return;
        }

        $this->failures[$key] = $active;
    }
}
