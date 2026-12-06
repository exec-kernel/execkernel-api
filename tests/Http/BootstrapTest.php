<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use ExecKernelApi\Infrastructure\Session\NullSessionStore;
use ExecKernelApi\Http\Middleware\ExecKernelExceptionMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelLoggingMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelMetricsMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelRateLimitMiddleware;
use ExecKernelApi\Http\Middleware\TraceIdMiddleware;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class BootstrapTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $this->app = $this->buildApp();
    }

    private function buildApp(?EndpointMetricsRegistry $metricsRegistry = null): App
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $now = time();
        $rootNodeId = $graphPayload['root_node_id'];
        $sessionStore = new InMemorySessionStore([
            'demo-session' => new SessionSnapshot(
                'demo-session',
                new SessionState(
                    $graphPayload['graph_code'],
                    $rootNodeId,
                    new Context([]),
                    new History([], [$rootNodeId]),
                    $now,
                    $now,
                    $now,
                    $graphPayload['graph_version'] ?? null,
                    $graphPayload['dsl_version'] ?? null,
                    flowId: $graphPayload['graph_id'] ?? null,
                ),
                'es',
            ),
        ]);

        return createApp($engine, $loader, $sessionStore, $metricsRegistry);
    }

    /**
     * @return list<class-string>
     */
    private function resolveMiddlewareStack(App $app): array
    {
        $dispatcher = $app->getMiddlewareDispatcher();
        $dispatcherReflection = new \ReflectionObject($dispatcher);
        $tipProperty = $dispatcherReflection->getProperty('tip');
        $tipProperty->setAccessible(true);
        $tip = $tipProperty->getValue($dispatcher);

        $stack = [];
        while (is_object($tip)) {
            $tipReflection = new \ReflectionObject($tip);
            if (!$tipReflection->hasProperty('middleware') || !$tipReflection->hasProperty('next')) {
                break;
            }

            $middlewareProperty = $tipReflection->getProperty('middleware');
            $middlewareProperty->setAccessible(true);
            $middleware = $middlewareProperty->getValue($tip);
            $stack[] = $middleware::class;

            $nextProperty = $tipReflection->getProperty('next');
            $nextProperty->setAccessible(true);
            $tip = $nextProperty->getValue($tip);
        }

        return $stack;
    }

    private function resolveSessionStore(App $app): \ExecKernelApi\Application\Ports\SessionStoreInterface
    {
        $routes = $app->getRouteCollector()->getRoutes();

        foreach ($routes as $route) {
            if ($route->getPattern() !== '/execkernel/session/start') {
                continue;
            }

            $callable = $route->getCallable();

            if (is_array($callable) && isset($callable[0]) && is_object($callable[0])) {
                $controller = $callable[0];
                $controllerReflection = new \ReflectionObject($controller);
                $sessionServiceProperty = $controllerReflection->getProperty('sessionService');
                $sessionServiceProperty->setAccessible(true);
                $sessionService = $sessionServiceProperty->getValue($controller);

                $serviceReflection = new \ReflectionObject($sessionService);
                $sessionStoreProperty = $serviceReflection->getProperty('sessionStore');
                $sessionStoreProperty->setAccessible(true);
                $sessionStore = $sessionStoreProperty->getValue($sessionService);

                if ($sessionStore instanceof \ExecKernelApi\Application\Ports\SessionStoreInterface) {
                    return $sessionStore;
                }
            }
        }

        throw new \RuntimeException('Unable to resolve session store from app routes.');
    }

    public function testExceptionMiddlewareWrapsHttpStack(): void
    {
        foreach ([null, new EndpointMetricsRegistry()] as $registry) {
            $stack = $this->resolveMiddlewareStack($this->buildApp($registry));

            $exceptionIndex = array_search(ExecKernelExceptionMiddleware::class, $stack, true);
            $traceIndex = array_search(TraceIdMiddleware::class, $stack, true);
            $metricsIndex = array_search(ExecKernelMetricsMiddleware::class, $stack, true);
            $loggingIndex = array_search(ExecKernelLoggingMiddleware::class, $stack, true);
            $rateLimitIndex = array_search(ExecKernelRateLimitMiddleware::class, $stack, true);

            self::assertNotFalse($exceptionIndex);
            self::assertNotFalse($traceIndex);
            self::assertNotFalse($loggingIndex);
            self::assertNotFalse($rateLimitIndex);
            if ($registry === null) {
                self::assertFalse($metricsIndex);
                self::assertLessThan($loggingIndex, $traceIndex);
            } else {
                self::assertNotFalse($metricsIndex);
                self::assertLessThan($metricsIndex, $traceIndex);
                self::assertLessThan($loggingIndex, $metricsIndex);
            }
            self::assertLessThan($rateLimitIndex, $loggingIndex);
            self::assertLessThan($exceptionIndex, $rateLimitIndex);
        }
    }

    public function testStartRouteReturnsOk(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $request->getBody()->write(json_encode([
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => ['foo' => 'bar'],
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('session_id', $payload);
        self::assertArrayHasKey('state', $payload);
        self::assertArrayHasKey('payload', $payload);
        self::assertArrayHasKey('trace_id', $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testNextRouteReturnsOk(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/next');
        $request->getBody()->write(json_encode([
            'session_id' => 'demo-session',
            'edge_id' => 10,
            'context' => ['foo' => 'bar'],
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('demo-session', $payload['session_id']);
        self::assertArrayHasKey('state', $payload);
        self::assertArrayHasKey('payload', $payload);
        self::assertArrayHasKey('trace_id', $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testResumeRouteReturnsOk(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume');
        $request->getBody()->write(json_encode([
            'session_id' => 'demo-session',
            'lang' => 'es',
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('demo-session', $payload['session_id']);
        self::assertArrayHasKey('state', $payload);
        self::assertArrayHasKey('payload', $payload);
        self::assertArrayHasKey('trace_id', $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testDeleteRouteReturnsOk(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('DELETE', '/execkernel/session/demo-session');
        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['deleted' => true, 'session_id' => 'demo-session', 'trace_id' => $payload['trace_id']], $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    public function testUnknownRouteReturnsNotFound(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');
        $response = $this->app->handle($request);

        self::assertSame(404, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('EK-FLOW-404', $payload['error']['code']);
        self::assertArrayHasKey('details', $payload['error']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }


    public function testCreateAppUsesNullSessionStoreWhenNotProvided(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();

        $app = createApp($engine, $loader, null, null);

        self::assertInstanceOf(NullSessionStore::class, $this->resolveSessionStore($app));
    }

    public function testCreateAppUsesInjectedInMemorySessionStore(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        $app = createApp($engine, $loader, $sessionStore, null);

        self::assertSame($sessionStore, $this->resolveSessionStore($app));
    }
    public function testInjectedMetricsRegistryCapturesCountsAndLatency(): void
    {
        $metricsRegistry = new EndpointMetricsRegistry();
        $app = $this->buildApp($metricsRegistry);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $request->getBody()->write(json_encode([
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => ['foo' => 'bar'],
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());

        $counts = $metricsRegistry->counts();
        $latencyTotals = $metricsRegistry->latencyTotals();
        $latencyCounts = $metricsRegistry->latencyCounts();

        self::assertSame(1, $counts['POST /execkernel/session/start 200'] ?? 0);
        self::assertArrayHasKey('POST /execkernel/session/start 200', $latencyTotals);
        self::assertArrayHasKey('POST /execkernel/session/start 200', $latencyCounts);
        self::assertGreaterThan(0.0, $latencyTotals['POST /execkernel/session/start 200']);
        self::assertSame(1, $latencyCounts['POST /execkernel/session/start 200']);
    }
}
