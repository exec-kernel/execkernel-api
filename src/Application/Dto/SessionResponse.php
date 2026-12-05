<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class SessionResponse
{
    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly array $state,
        public readonly array $payload,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $sessionId = $payload['session_id'] ?? null;
        $state = $payload['state'] ?? null;
        $responsePayload = $payload['payload'] ?? null;

        if (!is_string($sessionId) || trim($sessionId) === '') {
            throw new InvalidArgumentException('session_id must be a non-empty string');
        }

        if (!is_array($state)) {
            throw new InvalidArgumentException('state must be an array');
        }

        if (!is_array($responsePayload)) {
            throw new InvalidArgumentException('payload must be an array');
        }

        return new self($sessionId, $state, $responsePayload);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'state' => $this->state,
            'payload' => $this->payload,
        ];
    }
}
