<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class NextRequest
{
    /**
     * @param array<string, mixed>|null $context
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly int $edgeId,
        public readonly ?array $context = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $sessionId = $payload['session_id'] ?? null;
        $edgeId = $payload['edge_id'] ?? null;
        $hasContext = array_key_exists('context', $payload);
        $context = $hasContext ? $payload['context'] : null;

        if (is_string($sessionId)) {
            $sessionId = trim($sessionId);
        }

        if (!is_string($sessionId) || $sessionId === '') {
            throw new InvalidArgumentException('session_id must be a non-empty string');
        }

        if (!is_int($edgeId)) {
            throw new InvalidArgumentException('edge_id must be an integer');
        }

        if ($hasContext && $context === null) {
            throw new InvalidArgumentException('context must be an object');
        }

        $context = ContextSanitizer::sanitize($context);

        return new self($sessionId, $edgeId, $context);
    }
}
