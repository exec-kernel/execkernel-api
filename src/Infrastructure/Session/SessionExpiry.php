<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Session;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\SessionExpiredException;

final class SessionExpiry
{
    public static function expired(SessionState $state, ?int $ttl, int $now): bool
    {
        if ($ttl === null) return false;
        $activity = max($state->updatedAt, $state->lastTransitionAt);
        // Avoid overflow/coercion of integer timestamps at either end.
        return $now > PHP_INT_MIN + $ttl && $activity < $now - $ttl;
    }

    public static function assertWritable(SessionState $state, ?int $ttl, int $now): void
    {
        if (self::expired($state, $ttl, $now)) {
            throw new SessionExpiredException($state->createdAt, null, $ttl, 'store_ttl');
        }
    }
}
