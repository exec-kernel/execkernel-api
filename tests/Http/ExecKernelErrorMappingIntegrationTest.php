<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class ExecKernelErrorMappingIntegrationTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        $this->app = createApp($engine, $loader, $sessionStore);
    }

    public function testInvalidJsonPayloadReturnsStandardErrorFormat(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $request->getBody()->write('{invalid');
        $request->getBody()->rewind();

        $response = $this->app->handle($request->withHeader('Content-Type', 'application/json'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertSame('Invalid JSON payload', $payload['error']['message']);
        self::assertSame(400, $payload['error']['details']['http']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testUnknownRouteReturnsFeFlow404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');

        $response = $this->app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-FLOW-404', $payload['error']['code']);
        self::assertSame('Not Found', $payload['error']['message']);
        self::assertSame(404, $payload['error']['details']['http']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testSerializationFailureReturnsFeEngine500(): void
    {
        $app = $this->createAppWithFixture('serialization_error_graph.php');
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'serialization-error-flow',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('EK-ENGINE-500', $payload['error']['code']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }


    public function testControllerErrorReusesIncomingTraceId(): void
    {
        $traceId = 'trace-controller-error-400';
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'lang' => 'es',
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testRateLimitMiddlewareErrorReusesIncomingTraceId(): void
    {
        $app = $this->createAppWithFixture('demo_graph.php', 1);
        $sessionId = $this->startEdgeErrorFlowSession($app, 'demo-flow');
        $traceId = 'trace-middleware-rate-limit-429';

        $firstRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ])->withHeader('X-Trace-Id', $traceId);
        $app->handle($firstRequest);

        $secondRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $app->handle($secondRequest);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('EK-RATE-429', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testRateLimitMiddlewareErrorGeneratesTraceIdWhenHeaderMissing(): void
    {
        $app = $this->createAppWithFixture('demo_graph.php', 1);
        $sessionId = $this->startEdgeErrorFlowSession($app, 'demo-flow');

        $firstRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $app->handle($firstRequest);

        $secondRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);

        $response = $app->handle($secondRequest);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $traceId = $response->getHeaderLine('X-Trace-Id');

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('EK-RATE-429', $payload['error']['code']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $traceId);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
    }
    public function testDomainErrorMapsToEkCode(): void
    {
        $app = $this->createAppWithFixture('edge_error_graph.php');
        $sessionId = $this->startEdgeErrorFlowSession($app);

        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 999,
        ]);

        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-EDGE-404', $payload['error']['code']);
        self::assertSame('Edge no encontrado.', $payload['error']['message']);
        self::assertSame(400, $payload['error']['details']['http']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonRequest(string $method, string $path, array $payload)
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        $request->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();

        return $request->withHeader('Content-Type', 'application/json');
    }

    private function createAppWithFixture(string $fixture, int $rateLimitRequests = 30): App
    {
        $graphPayload = require __DIR__ . '/Fixtures/' . $fixture;
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        return createApp($engine, $loader, $sessionStore, null, $rateLimitRequests);
    }

    private function startEdgeErrorFlowSession(App $app, string $flow = 'edge-error-flow'): string
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => $flow,
            'lang' => 'es',
        ]);
        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return (string) ($payload['session_id'] ?? '');
    }
}
