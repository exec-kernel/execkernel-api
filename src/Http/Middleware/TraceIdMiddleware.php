<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\StreamFactory;
use ExecKernelApi\Http\Observability\RequestTrace;

final class TraceIdMiddleware implements MiddlewareInterface
{
    /**
     * @var \Closure(): string|null
     */
    private readonly ?\Closure $traceIdFactory;

    public function __construct(?callable $traceIdFactory = null)
    {
        $this->traceIdFactory = $traceIdFactory === null ? null : \Closure::fromCallable($traceIdFactory);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $traceId = $this->resolveTraceId($request);
        $request = $request->withAttribute('trace_id', $traceId)->withHeader('X-Trace-Id', $traceId);

        $response = $handler->handle($request);

        return $this->attachTraceId($response, $traceId);
    }

    private function resolveTraceId(ServerRequestInterface $request): string
    {
        return RequestTrace::resolve($request, $this->traceIdFactory);
    }

    private function attachTraceId(ResponseInterface $response, string $traceId): ResponseInterface
    {
        $bodyStream = $response->getBody();
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }

        $body = (string) $response->getBody();
        if ($bodyStream->isSeekable()) {
            $bodyStream->rewind();
        }

        if ($body === '') {
            return $response->withHeader('X-Trace-Id', $traceId);
        }

        if (!$this->isJsonResponse($response)) {
            return $response->withHeader('X-Trace-Id', $traceId);
        }

        $payload = $this->decodeJson($body);
        if (!$payload instanceof \stdClass) {
            return $response->withHeader('X-Trace-Id', $traceId);
        }

        if (property_exists($payload, 'error')) {
            unset($payload->trace_id);
            if ($payload->error instanceof \stdClass) {
                $details = $payload->error->details ?? new \stdClass();
                if (!$details instanceof \stdClass) {
                    $details = new \stdClass();
                }
                if (property_exists($payload->error, 'http') && !property_exists($details, 'http')) {
                    $details->http = $payload->error->http;
                }
                $details->trace_id = $traceId;
                $payload->error->details = $details;
                unset($payload->error->trace_id, $payload->error->http);
            }
        } else {
            $payload->trace_id = $traceId;
        }

        $stream = (new StreamFactory())->createStream(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
        );
        return $response->withBody($stream)
            ->withoutHeader('Content-Length')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Trace-Id', $traceId);
    }

    private function decodeJson(string $payload): mixed
    {
        try {
            return json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    private function isJsonResponse(ResponseInterface $response): bool
    {
        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return $contentType !== '' && str_contains($contentType, 'application/json');
    }
}
