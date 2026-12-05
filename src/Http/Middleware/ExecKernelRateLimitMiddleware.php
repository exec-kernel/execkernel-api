<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernelApi\Application\Dto\ErrorDetails;
use ExecKernelApi\Http\Observability\RequestTrace;
use ExecKernelApi\Application\Dto\ErrorResponse;
use ExecKernelApi\Http\JsonRequest;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Closure;
use Slim\Psr7\Factory\StreamFactory;

final class ExecKernelRateLimitMiddleware implements MiddlewareInterface
{
    /**
     * @var list<string>
     */
    public const DEFAULT_TARGET_ENDPOINTS = [
        '/execkernel/session/next',
        '/execkernel/session/resume',
    ];

    /**
     * @var array<string, list<int>>
     */
    private array $requestsBySession = [];
    private const MAX_TRACKED_SESSIONS = 4096;
    private ?int $lastSweep = null;

    /**
     * @param callable(ServerRequestInterface): bool|null $shouldApply
     * @param callable(): int|null $clock
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly int $maxRequests,
        private readonly int $windowSeconds,
        ?callable $shouldApply = null,
        ?callable $clock = null,
    ) {
        if ($this->maxRequests <= 0) {
            throw new \InvalidArgumentException('maxRequests must be a positive integer');
        }

        if ($this->windowSeconds <= 0) {
            throw new \InvalidArgumentException('windowSeconds must be a positive integer');
        }

        $this->shouldApply = Closure::fromCallable($shouldApply ?? static function (ServerRequestInterface $request): bool {
            $path = $request->getUri()->getPath();

            return in_array($path, self::DEFAULT_TARGET_ENDPOINTS, true);
        });
        $this->clock = Closure::fromCallable($clock ?? static fn (): int => time());
    }

    private readonly Closure $shouldApply;

    private readonly Closure $clock;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $shouldApply = $this->shouldApply;
        if (!$shouldApply($request)) {
            return $handler->handle($request);
        }

        [$sessionId, $request] = $this->extractSessionId($request);
        if ($sessionId === null) {
            return $handler->handle($request);
        }

        $bucket = hash('sha256', $sessionId);
        $clock = $this->clock;
        $now = $clock();
        // Clamp backwards wall-clock changes, and bound memory even under churn.
        $now = $this->lastSweep === null ? $now : max($now,$this->lastSweep);
        $windowStart = $now < PHP_INT_MIN + $this->windowSeconds - 1
            ? PHP_INT_MIN : $now - ($this->windowSeconds - 1);
        if ($this->lastSweep !== $now) {
            foreach ($this->requestsBySession as $key=>$instants) {
                if ($instants[array_key_last($instants)] < $windowStart) unset($this->requestsBySession[$key]);
            }
            $this->lastSweep=$now;
        }
        if (!isset($this->requestsBySession[$bucket]) && count($this->requestsBySession)>=self::MAX_TRACKED_SESSIONS) {
            return $this->tooManyRequestsResponse($request,$sessionId);
        }
        $requestInstants = $this->requestsBySession[$bucket] ?? [];
        $requestInstants = array_values(array_filter(
            $requestInstants,
            static fn (int $instant): bool => $instant >= $windowStart,
        ));

        if (count($requestInstants) >= $this->maxRequests) {
            return $this->tooManyRequestsResponse($request, $sessionId);
        }

        $requestInstants[] = $now;
        $this->requestsBySession[$bucket] = $requestInstants;

        return $handler->handle($request);
    }

    /**
     * @return array{0: ?string, 1: ServerRequestInterface}
     */
    private function extractSessionId(ServerRequestInterface $request): array
    {
        $stream = $request->getBody();
        $body = (string) $stream;
        $updatedRequest = $request;
        if ($stream->isSeekable()) {
            $stream->rewind();
        } else {
            $updatedRequest = $request->withBody((new StreamFactory())->createStream($body));
        }

        if (trim($body) === '') {
            return [null, $updatedRequest];
        }

        // Regla explícita: body no JSON válido => no limitar para no romper la request.
        try {
            $payload = JsonRequest::decode($body);
        } catch (\JsonException) {
            return [null, $updatedRequest];
        }

        // Regla explícita: JSON válido pero no objeto => no limitar.
        if (!is_array($payload)) {
            return [null, $updatedRequest];
        }

        // Regla explícita: falta session_id (o viene vacío/no string) => no limitar.
        $sessionId = $payload['session_id'] ?? null;
        if (!is_string($sessionId) || trim($sessionId) === '') {
            return [null, $updatedRequest];
        }

        return [trim($sessionId), $updatedRequest];
    }

    private function tooManyRequestsResponse(ServerRequestInterface $request, string $sessionId): ResponseInterface
    {
        $traceId = $this->resolveTraceId($request);
        $payload = (new ErrorResponse(new ErrorDetails(
            'EK-RATE-429',
            'Rate limit exceeded for session.',
            429,
            $traceId,
            [
                'session_id' => $sessionId,
                'window_seconds' => $this->windowSeconds,
                'max_requests' => $this->maxRequests,
                'trace_id' => $traceId,
            ],
        )))->toArray();

        $stream = (new StreamFactory())->createStream(json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->responseFactory
            ->createResponse(429)
            ->withBody($stream)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Trace-Id', $traceId);
    }

    private function resolveTraceId(ServerRequestInterface $request): string
    {
        return RequestTrace::resolve($request);
    }
}
