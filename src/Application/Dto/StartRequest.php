<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class StartRequest
{
    /**
     * @param array<string, mixed>|null $context
     */
    public function __construct(
        public readonly string|int $flow,
        public readonly ?string $lang = null,
        public readonly ?array $context = null,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $flow = $payload['flow'] ?? null;
        $lang = $payload['lang'] ?? null;
        $hasContext = array_key_exists('context', $payload);
        $context = $hasContext ? $payload['context'] : null;

        if (is_string($flow)) {
            $flow = trim($flow);
        }

        if (!(is_string($flow) || is_int($flow)) || (is_string($flow) && $flow === '')) {
            throw new InvalidArgumentException('flow must be a non-empty string or integer');
        }

        if (is_int($flow) && $flow <= 0) {
            throw new InvalidArgumentException('flow must be a positive integer');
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

        if ($hasContext && $context === null) {
            throw new InvalidArgumentException('context must be an object');
        }

        $context = ContextSanitizer::sanitize($context);

        return new self($flow, $lang, $context);
    }
}
