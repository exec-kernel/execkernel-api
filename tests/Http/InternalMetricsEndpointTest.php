<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Http\Middleware\DeploymentAccessMiddleware;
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

    public function testDefaultApplicationDoesNotExposeMetrics(): void
    {
        $app = createApp(
            (new ExecKernelFactory())->build(),
            new ArrayGraphLoader(require __DIR__ . '/Fixtures/demo_graph.php'),
            new InMemorySessionStore(),
        );
        $factory = new ServerRequestFactory();
        foreach (['GET', 'HEAD', 'POST'] as $method) {
            $response = $app->handle($factory->createServerRequest($method, '/internal/metrics'));
            self::assertSame(404, $response->getStatusCode());
            self::assertStringNotContainsString('latency_totals', (string) $response->getBody());
        }
        $request = $factory->createServerRequest('POST', '/execkernel/session/start')
            ->withHeader('Content-Type', 'application/json');
        $request->getBody()->write('{"flow":"demo-flow","lang":"es"}');
        $request->getBody()->rewind();
        self::assertSame(200, $app->handle($request)->getStatusCode());
    }

    public function testDeploymentDoesNotExposeMetricsEvenWhenExplicitlyInjected(): void
    {
        $token = bin2hex(random_bytes(32));
        $this->app->add(new DeploymentAccessMiddleware($token));
        $factory = new ServerRequestFactory();
        foreach (['/internal/metrics', '/%69nternal/metrics', '/internal/%6detrics'] as $uri) {
            $request = $factory->createServerRequest('GET', $uri);
            foreach ([$request, $request->withHeader('Authorization', 'Bearer ' . $token)] as $candidate) {
                self::assertSame(404, $this->app->handle($candidate)->getStatusCode(), $uri);
            }
        }
        self::assertSame([], $this->metricsRegistry->counts());
    }

    public function testDocumentedRouteProtectionRequiresOneValidBearer(): void
    {
        $makeApp = require dirname(__DIR__, 2) . '/docs/examples/production/protected-internal-metrics.php';
        $token = bin2hex(random_bytes(32));
        $app = $makeApp(
            (new ExecKernelFactory())->build(),
            new ArrayGraphLoader(require __DIR__ . '/Fixtures/demo_graph.php'),
            new InMemorySessionStore(),
            $token,
        );
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('GET', '/internal/metrics');
        foreach ([
            $request,
            $request->withHeader('Authorization', 'Bearer wrong'),
            $request->withHeader('Authorization', $token),
            $request->withHeader('Authorization', ['Bearer ' . $token, 'Bearer ' . $token]),
            $request->withHeader('Authorization', 'Bearer ' . $token . ', Bearer wrong'),
        ] as $candidate) {
            $response = $app->handle($candidate);
            self::assertSame(401, $response->getStatusCode());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            self::assertSame('Bearer realm="ExecKernel metrics"', $response->getHeaderLine('WWW-Authenticate'));
            self::assertStringNotContainsString('latency_totals', (string) $response->getBody());
        }
        // Check the actual route middleware also protects accepted URI aliases.
        foreach (['/%69nternal/metrics', '/internal/%6detrics', '/internal/metrics?scope=all'] as $uri) {
            $response = $app->handle($factory->createServerRequest('GET', $uri));
            self::assertContains($response->getStatusCode(), [401, 404]);
            self::assertStringNotContainsString('latency_totals', (string) $response->getBody());
        }
        $start = $factory->createServerRequest('POST', '/execkernel/session/start')
            ->withHeader('Content-Type', 'application/json');
        $start->getBody()->write('{"flow":"demo-flow","lang":"es"}');
        $start->getBody()->rewind();
        self::assertSame(200, $app->handle($start)->getStatusCode());
        $response = $app->handle($request->withHeader('Authorization', 'Bearer ' . $token));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $body['counts']['POST /execkernel/session/start 200']);
        self::assertStringNotContainsString($token, (string) $response->getBody());
    }

    public function testDocumentedProtectionRejectsMissingSecret(): void
    {
        $makeApp = require dirname(__DIR__, 2) . '/docs/examples/production/protected-internal-metrics.php';
        $this->expectException(\InvalidArgumentException::class);
        $makeApp(
            (new ExecKernelFactory())->build(),
            new ArrayGraphLoader(require __DIR__ . '/Fixtures/demo_graph.php'),
            new InMemorySessionStore(),
            '',
        );
    }

    public function testInternalMetricsEndpointReturns200AndExpectedJsonStructure(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/internal/metrics');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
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
