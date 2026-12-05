<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernelApi\Application\Dto\ErrorDetails;
use ExecKernelApi\Http\Observability\RequestTrace;
use ExecKernelApi\Application\Dto\ErrorResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Handlers\ErrorHandler;
use Slim\Interfaces\CallableResolverInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;

final class ExecKernelErrorHandler extends ErrorHandler
{
    private readonly ExecKernelErrorMapper $errorMapper;

    public function __construct(
        CallableResolverInterface $callableResolver,
        ResponseFactoryInterface $responseFactory,
        ?ResponseInterface $response = null,
        ?LoggerInterface $logger = null,
        ?ExecKernelErrorMapper $errorMapper = null,
    ) {
        parent::__construct($callableResolver, $responseFactory, $response, $logger);
        $this->errorMapper = $errorMapper ?? new ExecKernelErrorMapper();
    }

    protected function respond(): ResponseInterface
    {
        $traceId = $this->resolveTraceId($this->request);
        $exception = $this->exception;
        $mapping = $exception ? $this->errorMapper->map($exception) : [
            'code' => 'EK-ENGINE-500',
            'http' => 500,
            'message' => 'Unexpected error',
        ];
        $payloadData = (new ErrorResponse(new ErrorDetails(
            $mapping['code'],
            $mapping['message'],
            $mapping['http'],
            $traceId,
        )))->toArray();

        try {
            $payload = json_encode($payloadData, JSON_THROW_ON_ERROR);
            $statusCode = $mapping['http'];
        } catch (\JsonException) {
            $payload = json_encode($this->minimalErrorPayload($traceId), JSON_THROW_ON_ERROR);
            $statusCode = 500;
        }

        $response = $this->responseFactory->createResponse($statusCode);
        $response->getBody()->write($payload);

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Trace-Id', $traceId);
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

    private function generateTraceId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function resolveTraceId(ServerRequestInterface $request): string
    {
        return RequestTrace::resolve($request);
    }
}
