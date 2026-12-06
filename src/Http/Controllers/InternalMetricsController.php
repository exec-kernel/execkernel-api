<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Controllers;

use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class InternalMetricsController
{
    public function __construct(private readonly EndpointMetricsRegistry $metricsRegistry)
    {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = [
            'counts' => $this->metricsRegistry->counts(),
            'latency_totals' => $this->metricsRegistry->latencyTotals(),
            'latency_counts' => $this->metricsRegistry->latencyCounts(),
            'error_counts' => $this->metricsRegistry->errorCounts(),
        ];

        $response->getBody()->write((string) json_encode($payload, JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
}
