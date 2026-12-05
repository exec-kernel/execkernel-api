<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class DeleteSessionResponse
{
    public function __construct(
        public readonly bool $deleted,
        public readonly ?string $sessionId,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $deleted = $payload['deleted'] ?? null;
        $sessionId = $payload['session_id'] ?? null;

        if (!is_bool($deleted)) {
            throw new InvalidArgumentException('deleted must be a boolean');
        }

        if ($sessionId !== null) {
            if (!is_string($sessionId) || trim($sessionId) === '') {
                throw new InvalidArgumentException('session_id must be a non-empty string when provided');
            }
        }

        return new self($deleted, $sessionId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'deleted' => $this->deleted,
            'session_id' => $this->sessionId,
        ];
    }
}
