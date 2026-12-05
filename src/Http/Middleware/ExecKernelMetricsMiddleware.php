<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ExecKernelApi\Http\Observability\RequestLabels;
use ExecKernelApi\Http\Observability\RequestTrace;

final class ExecKernelMetricsMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly EndpointMetricsRegistry $metrics)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startTime = hrtime(true);
        $response = $handler->handle($request);
        $endTime = hrtime(true);

        $endpoint = RequestLabels::endpoint($request);

        $method = RequestLabels::method($request);
        $statusCode = $response->getStatusCode();

        $this->metrics->increment($method, $endpoint, $statusCode);
        $this->metrics->recordLatency($method, $endpoint, $statusCode, ($endTime - $startTime) / 1e9);
        if ($statusCode >= 400) {
            $this->metrics->incrementError($method, $endpoint);
        }

        return $response;
    }
}
