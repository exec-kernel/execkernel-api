<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class DeleteRequest
{
    public function __construct(
        public readonly string $sessionId,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $sessionId = $payload['session_id'] ?? null;

        if (is_string($sessionId)) {
            $sessionId = trim($sessionId);
        }

        if (!is_string($sessionId) || $sessionId === '') {
            throw new InvalidArgumentException('session_id must be a non-empty string');
        }

        return new self($sessionId);
    }
}
