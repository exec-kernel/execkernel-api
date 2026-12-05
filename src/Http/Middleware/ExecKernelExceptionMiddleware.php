<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernelApi\Application\Dto\ErrorDetails;
use ExecKernelApi\Http\Observability\RequestTrace;
use ExecKernelApi\Application\Dto\ErrorResponse;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\StreamFactory;

final class ExecKernelExceptionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        ?ExecKernelErrorMapper $errorMapper = null,
    ) {
        $this->errorMapper = $errorMapper ?? new ExecKernelErrorMapper();
    }

    private readonly ExecKernelErrorMapper $errorMapper;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $traceId = $this->resolveTraceId($request);

        try {
            $response = $handler->handle($request);
        } catch (\Throwable $exception) {
            return $this->errorResponse($exception, $traceId);
        }

        return $response;
    }

    private function resolveTraceId(ServerRequestInterface $request): string
    {
        return RequestTrace::resolve($request);
    }

    private function errorResponse(\Throwable $exception, string $traceId): ResponseInterface
    {
        $mapping = $this->errorMapper->map($exception);

        $payload = (new ErrorResponse(new ErrorDetails(
            $mapping['code'],
            $mapping['message'],
            $mapping['http'],
            $traceId,
        )))->toArray();

        $response = $this->responseFactory->createResponse($mapping['http']);

        try {
            return $this->withJsonPayload($response, $payload)
                ->withHeader('X-Trace-Id', $traceId);
        } catch (\JsonException) {
            $fallbackResponse = $this->responseFactory->createResponse(500);
            $fallbackPayload = $this->minimalErrorPayload($traceId);

            return $this->withJsonPayload($fallbackResponse, $fallbackPayload)
                ->withHeader('X-Trace-Id', $traceId);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function minimalErrorPayload(string $traceId): array
    {
        return [
            'error' => [
                'code' => 'EK-ENGINE-500',
                'message' => 'Unexpected error',
                'details' => [
                    'http' => 500,
                    'trace_id' => $traceId,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function withJsonPayload(ResponseInterface $response, array $payload): ResponseInterface
    {
        $stream = (new StreamFactory())->createStream(json_encode($payload, JSON_THROW_ON_ERROR));

        return $response
            ->withBody($stream)
            ->withHeader('Content-Type', 'application/json');
    }
}
