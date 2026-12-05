<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ExecKernelApi\Http\Observability\RequestLabels;
use ExecKernelApi\Http\Observability\RequestTrace;

final class ExecKernelLoggingMiddleware implements MiddlewareInterface
{
    /**
     * @var \Closure(array<string, mixed>): void
     */
    private readonly \Closure $logger;

    public function __construct(?callable $logger = null)
    {
        $this->logger = $logger === null
            ? static function (array $entry): void {
                error_log(json_encode($entry, JSON_THROW_ON_ERROR));
            }
            : \Closure::fromCallable($logger);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        try {
            $this->logResponse($request, $response);
        } catch (\Throwable) {
            // A diagnostic sink cannot overturn an already committed response.
        }

        return $response;
    }

    private function logResponse(ServerRequestInterface $request, ResponseInterface $response): void
    {
        $endpoint = RequestLabels::endpoint($request);

        $traceId = $request->getAttribute('trace_id');
        if (!RequestTrace::valid($traceId)) $traceId = null;
        $payload = $this->decodeJson($response);
        $ekCode = null;

        if (is_array($payload) && isset($payload['error']) && is_array($payload['error'])) {
            $ekCode = $payload['error']['code'] ?? null;
        }

        ($this->logger)([
            'trace_id' => is_string($traceId) ? $traceId : null,
            'endpoint' => $endpoint,
            'method' => RequestLabels::method($request),
            'status' => $response->getStatusCode(),
            'ek_code' => is_string($ekCode) && preg_match('/^EK-[A-Z0-9-]{1,48}$/D',$ekCode) === 1 ? $ekCode : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(ResponseInterface $response): ?array
    {
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $raw = (string) $body;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
