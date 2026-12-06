<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Http\Middleware\ExecKernelMetricsMiddleware;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use ExecKernelApi\Infrastructure\Session\NullSessionStore;
use PHPUnit\Framework\TestCase;
use Slim\App;

final class AppEntrypointTest extends TestCase
{
    /**
     * @return iterable<string, array{0: string}>
     */
    public static function missingEngineOrLoaderProvider(): iterable
    {
        yield 'missing engine' => ['engine'];
        yield 'missing loader' => ['loader'];
    }

    public function testThrowsWhenDependenciesVariableMissing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: define $execKernelDependencies with required keys [engine, loader] before requiring src/Http/app.php.');

        $this->loadApp(null, false);
    }

    public function testThrowsWhenDependenciesVariableIsNotArray(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: $execKernelDependencies must be an array with required keys [engine, loader].');

        $this->loadApp(new \stdClass());
    }

    /**
     * @dataProvider missingEngineOrLoaderProvider
     */
    public function testThrowsWhenEngineOrLoaderMissing(string $missingKey): void
    {
        $dependencies = $this->buildDependencies();
        unset($dependencies[$missingKey]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(sprintf(
            'ExecKernel bootstrap misconfigured: missing required dependencies [%s]. Provide them in $execKernelDependencies before requiring src/Http/app.php.',
            $missingKey,
        ));

        $this->loadApp($dependencies);
    }

    public function testThrowsWhenEngineTypeIsInvalid(): void
    {
        $dependencies = $this->buildDependencies(['engine' => new \stdClass()]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: dependency "engine" must be an instance of ExecKernel.');

        $this->loadApp($dependencies);
    }

    public function testThrowsWhenLoaderTypeIsInvalid(): void
    {
        $dependencies = $this->buildDependencies(['loader' => new \stdClass()]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: dependency "loader" must implement GraphLoaderInterface.');

        $this->loadApp($dependencies);
    }

    public function testThrowsWhenMetricsRegistryInvalid(): void
    {
        $dependencies = $this->buildDependencies([
            'metrics_registry' => new \stdClass(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: optional dependency "metrics_registry" must be an EndpointMetricsRegistry.');

        $this->loadApp($dependencies);
    }

    public function testThrowsWhenSessionStoreInvalid(): void
    {
        $dependencies = $this->buildDependencies([
            'session_store' => new \stdClass(),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: optional dependency "session_store" must implement SessionStoreInterface.');

        $this->loadApp($dependencies);
    }


    public function testThrowsWhenUnsupportedDependencyIsProvided(): void
    {
        $dependencies = $this->buildDependencies(['unsupported_option' => true]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ExecKernel bootstrap misconfigured: unsupported dependency keys.');

        $this->loadApp($dependencies);
    }

    public function testReturnsSlimAppWithDefaultNullSessionStore(): void
    {
        $app = $this->loadApp($this->buildDependencies());

        self::assertInstanceOf(App::class, $app);
        self::assertInstanceOf(NullSessionStore::class, $this->resolveSessionStore($app));
    }

    public function testUsesInjectedInMemorySessionStore(): void
    {
        $sessionStore = new InMemorySessionStore();
        $app = $this->loadApp($this->buildDependencies([
            'session_store' => $sessionStore,
        ]));

        self::assertSame($sessionStore, $this->resolveSessionStore($app));
    }

    public function testMetricsAreDisabledWhenRegistryIsOmittedOrNull(): void
    {
        foreach ([[], ['metrics_registry' => null]] as $overrides) {
            $app = $this->loadApp($this->buildDependencies($overrides));
            self::assertNull($this->resolveMetricsRegistry($app));
            $patterns = array_map(static fn ($route) => $route->getPattern(), $app->getRouteCollector()->getRoutes());
            self::assertNotContains('/internal/metrics', $patterns);
        }
    }

    public function testUsesInjectedEndpointMetricsRegistry(): void
    {
        $metricsRegistry = new EndpointMetricsRegistry();
        $app = $this->loadApp($this->buildDependencies([
            'metrics_registry' => $metricsRegistry,
        ]));

        self::assertSame($metricsRegistry, $this->resolveMetricsRegistry($app));
    }

    /**
     * @param array<string, mixed>|object|null $dependencies
     */
    private function loadApp(array|object|null $dependencies, bool $defineDependencies = true): mixed
    {
        if ($defineDependencies) {
            $execKernelDependencies = $dependencies;
        }

        return require __DIR__ . '/../../src/Http/app.php';
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function buildDependencies(array $overrides = []): array
    {
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();

        return array_merge([
            'engine' => $engine,
            'loader' => $loader,
        ], $overrides);
    }

    private function resolveSessionStore(App $app): SessionStoreInterface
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

                if ($sessionStore instanceof SessionStoreInterface) {
                    return $sessionStore;
                }
            }
        }

        throw new \RuntimeException('Unable to resolve session store from app routes.');
    }


    private function resolveMetricsRegistry(App $app): ?EndpointMetricsRegistry
    {
        $dispatcher = $app->getMiddlewareDispatcher();
        $dispatcherReflection = new \ReflectionObject($dispatcher);
        $tipProperty = $dispatcherReflection->getProperty('tip');
        $tipProperty->setAccessible(true);
        $tip = $tipProperty->getValue($dispatcher);

        while (is_object($tip)) {
            $tipReflection = new \ReflectionObject($tip);
            if (!$tipReflection->hasProperty('middleware') || !$tipReflection->hasProperty('next')) {
                break;
            }

            $middlewareProperty = $tipReflection->getProperty('middleware');
            $middlewareProperty->setAccessible(true);
            $middleware = $middlewareProperty->getValue($tip);

            if ($middleware instanceof ExecKernelMetricsMiddleware) {
                $metricsReflection = new \ReflectionObject($middleware);
                $registryProperty = $metricsReflection->getProperty('metrics');
                $registryProperty->setAccessible(true);
                $registry = $registryProperty->getValue($middleware);

                if ($registry instanceof EndpointMetricsRegistry) {
                    return $registry;
                }
            }

            $nextProperty = $tipReflection->getProperty('next');
            $nextProperty->setAccessible(true);
            $tip = $nextProperty->getValue($tip);
        }

        return null;
    }
}
