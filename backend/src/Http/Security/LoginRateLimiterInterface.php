<?php

declare(strict_types=1);

namespace App\Http\Security;

/**
 * Contract for sliding-window login failure rate limiting.
 */
interface LoginRateLimiterInterface
{
    public function isBlocked(string $key): bool;

    public function remainingAttempts(string $key): int;

    public function retryAfterSeconds(string $key): int;

    public function recordFailure(string $key): int;

    public function reset(string $key): void;
}
