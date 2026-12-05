<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class InternalMetricsEndpointTest extends TestCase
{
    private EndpointMetricsRegistry $metricsRegistry;

    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';

        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $this->metricsRegistry = new EndpointMetricsRegistry();

        $this->app = createApp($engine, $loader, new InMemorySessionStore(), $this->metricsRegistry);
    }

    public function testInternalMetricsEndpointReturns200AndExpectedJsonStructure(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/internal/metrics');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('counts', $payload);
        self::assertArrayHasKey('latency_totals', $payload);
        self::assertArrayHasKey('latency_counts', $payload);
        self::assertArrayHasKey('error_counts', $payload);
        self::assertIsArray($payload['counts']);
        self::assertIsArray($payload['latency_totals']);
        self::assertIsArray($payload['latency_counts']);
        self::assertIsArray($payload['error_counts']);
    }

    public function testInternalMetricsEndpointReturnsTraceIdInPayloadAndHeader(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/internal/metrics');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('trace_id', $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testInternalMetricsEndpointIncludesSessionEndpointMetricsAfterInvocations(): void
    {
        $startRequest = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $startRequest->getBody()->write((string) json_encode([
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => ['source' => 'metrics-test'],
        ], JSON_THROW_ON_ERROR));
        $startRequest->getBody()->rewind();
        $startRequest = $startRequest->withHeader('Content-Type', 'application/json');
        $startResponse = $this->app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());

        $metricsRequest = (new ServerRequestFactory())->createServerRequest('GET', '/internal/metrics');
        $metricsResponse = $this->app->handle($metricsRequest);
        $payload = json_decode((string) $metricsResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $metricsResponse->getStatusCode());
        self::assertArrayHasKey('POST /execkernel/session/start 200', $payload['counts']);
        self::assertArrayHasKey('POST /execkernel/session/start 200', $payload['latency_totals']);
        self::assertArrayHasKey('POST /execkernel/session/start 200', $payload['latency_counts']);
    }
}
