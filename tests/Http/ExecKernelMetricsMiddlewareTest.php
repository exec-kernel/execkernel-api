<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernelApi\Http\Middleware\ExecKernelMetricsMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelExceptionMiddleware;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Response;

final class ExecKernelMetricsMiddlewareTest extends TestCase
{
    public function testIncrementsEndpointCounters(): void
    {
        $registry = new EndpointMetricsRegistry();
        $middleware = new ExecKernelMetricsMiddleware($registry);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $middleware->process($request, $handler);

        $counts = $registry->counts();
        self::assertSame(1, $counts['POST /execkernel/session/start 200'] ?? 0);
    }

    public function testRecordsLatencyAndErrorCounts(): void
    {
        $registry = new EndpointMetricsRegistry();
        $middleware = new ExecKernelMetricsMiddleware($registry);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/execkernel/session/next');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                usleep(1000);
                return new Response(500);
            }
        };

        $middleware->process($request, $handler);

        $latencyTotals = $registry->latencyTotals();
        $latencyCounts = $registry->latencyCounts();
        $errorCounts = $registry->errorCounts();

        self::assertArrayHasKey('GET /execkernel/session/next 500', $latencyTotals);
        self::assertArrayHasKey('GET /execkernel/session/next 500', $latencyCounts);
        self::assertGreaterThan(0.0, $latencyTotals['GET /execkernel/session/next 500']);
        self::assertSame(1, $latencyCounts['GET /execkernel/session/next 500']);
        self::assertSame(1, $errorCounts['GET /execkernel/session/next'] ?? 0);
    }

    public function testCountsErrorsWhenHandlerThrows(): void
    {
        $registry = new EndpointMetricsRegistry();
        $middleware = new ExecKernelMetricsMiddleware($registry);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/execkernel/session/next');
        $exceptionMiddleware = new ExecKernelExceptionMiddleware(new ResponseFactory());

        $handler = new class($exceptionMiddleware) implements RequestHandlerInterface {
            public function __construct(private readonly ExecKernelExceptionMiddleware $exceptionMiddleware)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $throwingHandler = new class implements RequestHandlerInterface {
                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        throw new \RuntimeException('boom');
                    }
                };

                return $this->exceptionMiddleware->process($request, $throwingHandler);
            }
        };

        $middleware->process($request, $handler);

        $counts = $registry->counts();
        $errorCounts = $registry->errorCounts();

        self::assertSame(1, $counts['GET /execkernel/session/next 500'] ?? 0);
        self::assertSame(1, $errorCounts['GET /execkernel/session/next'] ?? 0);
    }

    public function testCountsInputErrorsWhenHandlerThrows(): void
    {
        $registry = new EndpointMetricsRegistry();
        $middleware = new ExecKernelMetricsMiddleware($registry);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $exceptionMiddleware = new ExecKernelExceptionMiddleware(new ResponseFactory());

        $handler = new class($exceptionMiddleware) implements RequestHandlerInterface {
            public function __construct(private readonly ExecKernelExceptionMiddleware $exceptionMiddleware)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $throwingHandler = new class implements RequestHandlerInterface {
                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        throw new \InvalidArgumentException('invalid input');
                    }
                };

                return $this->exceptionMiddleware->process($request, $throwingHandler);
            }
        };

        $middleware->process($request, $handler);

        $counts = $registry->counts();
        $errorCounts = $registry->errorCounts();

        self::assertSame(1, $counts['POST /execkernel/session/start 400'] ?? 0);
        self::assertSame(1, $errorCounts['POST /execkernel/session/start'] ?? 0);
    }
}
