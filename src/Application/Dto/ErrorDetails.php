<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Dto;

use InvalidArgumentException;

final class ErrorDetails
{
    public function __construct(
        public readonly string $code,
        public readonly string $message,
        public readonly int $http,
        public readonly string $traceId,
        /**
         * @var array<string, mixed>
         */
        public readonly array $details = [],
    ) {
        if (trim($this->code) === '') {
            throw new InvalidArgumentException('code must be a non-empty string');
        }

        if (trim($this->message) === '') {
            throw new InvalidArgumentException('message must be a non-empty string');
        }

        if ($this->http <= 0) {
            throw new InvalidArgumentException('http must be a positive integer');
        }

        if (trim($this->traceId) === '') {
            throw new InvalidArgumentException('trace_id must be a non-empty string');
        }

        foreach (array_keys($this->details) as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('details must use string keys');
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $code = $payload['code'] ?? null;
        $message = $payload['message'] ?? null;
        $details = $payload['details'] ?? null;
        $http = null;
        $traceId = null;
        $extraDetails = [];

        if ($details !== null) {
            if (!is_array($details)) {
                throw new InvalidArgumentException('details must be an array');
            }

            $http = $details['http'] ?? null;
            $traceId = $details['trace_id'] ?? null;
            $extraDetails = $details;
            unset($extraDetails['http'], $extraDetails['trace_id']);
        } else {
            $http = $payload['http'] ?? null;
            $traceId = $payload['trace_id'] ?? null;
        }

        if (!is_string($code) || trim($code) === '') {
            throw new InvalidArgumentException('code must be a non-empty string');
        }

        if (!is_string($message) || trim($message) === '') {
            throw new InvalidArgumentException('message must be a non-empty string');
        }

        if (!is_int($http) || $http <= 0) {
            throw new InvalidArgumentException('http must be a positive integer');
        }

        if (!is_string($traceId) || trim($traceId) === '') {
            throw new InvalidArgumentException('trace_id must be a non-empty string');
        }

        return new self($code, $message, $http, $traceId, $extraDetails);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $details = ['http' => $this->http, 'trace_id' => $this->traceId];
        if ($this->details !== []) {
            $details = $details + $this->details;
        }

        return [
            'code' => $this->code,
            'message' => $this->message,
            'details' => $details,
        ];
    }
}
