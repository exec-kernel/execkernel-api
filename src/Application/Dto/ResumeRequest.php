<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class ResumeRequest
{
    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $lang = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $sessionId = $payload['session_id'] ?? null;
        $lang = $payload['lang'] ?? null;

        if (is_string($sessionId)) {
            $sessionId = trim($sessionId);
        }

        if (!is_string($sessionId) || $sessionId === '') {
            throw new InvalidArgumentException('session_id must be a non-empty string');
        }

        if (array_key_exists('lang', $payload) && !is_string($lang)) {
            throw new InvalidArgumentException('lang must be a string when provided');
        }

        if (is_string($lang)) {
            $lang = trim($lang);
            if ($lang === '') {
                throw new InvalidArgumentException('lang must be a non-empty string when provided');
            }
        }

        return new self($sessionId, $lang);
    }
}
