<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class ErrorResponse
{
    public function __construct(public readonly ErrorDetails $error)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $error = $payload['error'] ?? null;

        if (!is_array($error)) {
            throw new InvalidArgumentException('error must be an array');
        }

        return new self(ErrorDetails::fromArray($error));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'error' => $this->error->toArray(),
        ];
    }
}
