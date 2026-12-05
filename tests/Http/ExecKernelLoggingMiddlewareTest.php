<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernelApi\Http\Middleware\ExecKernelLoggingMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelExceptionMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Response;

final class ExecKernelLoggingMiddlewareTest extends TestCase
{
    public function testLogsStructuredEntryWithEndpointAndEkCodeField(): void
    {
        $entries = [];
        $middleware = new ExecKernelLoggingMiddleware(static function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/execkernel/session/start')
            ->withAttribute('trace_id', 'trace-test');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $middleware->process($request, $handler);

        self::assertCount(1, $entries);
        self::assertSame('trace-test', $entries[0]['trace_id']);
        self::assertSame('/execkernel/session/start', $entries[0]['endpoint']);
        self::assertSame('GET', $entries[0]['method']);
        self::assertSame(200, $entries[0]['status']);
        self::assertArrayHasKey('ek_code', $entries[0]);
    }

    public function testLogsEkCodeWhenHandlerThrows(): void
    {
        $entries = [];
        $middleware = new ExecKernelLoggingMiddleware(static function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/execkernel/session/next')
            ->withAttribute('trace_id', 'trace-error');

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

        self::assertCount(1, $entries);
        self::assertSame('trace-error', $entries[0]['trace_id']);
        self::assertSame('/execkernel/session/next', $entries[0]['endpoint']);
        self::assertSame('POST', $entries[0]['method']);
        self::assertSame(500, $entries[0]['status']);
        self::assertSame('EK-ENGINE-500', $entries[0]['ek_code']);
    }

    public function testLogsEkCodeForInputErrorsWhenHandlerThrows(): void
    {
        $entries = [];
        $middleware = new ExecKernelLoggingMiddleware(static function (array $entry) use (&$entries): void {
            $entries[] = $entry;
        });

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/execkernel/session/start')
            ->withAttribute('trace_id', 'trace-input');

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

        self::assertCount(1, $entries);
        self::assertSame('trace-input', $entries[0]['trace_id']);
        self::assertSame('/execkernel/session/start', $entries[0]['endpoint']);
        self::assertSame('POST', $entries[0]['method']);
        self::assertSame(400, $entries[0]['status']);
        self::assertSame('EK-INPUT-400', $entries[0]['ek_code']);
    }
}
