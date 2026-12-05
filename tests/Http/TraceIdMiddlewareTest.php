<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernelApi\Http\Middleware\TraceIdMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class TraceIdMiddlewareTest extends TestCase
{
    public function testAddsTraceIdToResponsePayloadAndHeader(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'trace-test');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('trace-test', $payload['trace_id']);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testReusesIncomingTraceIdForSuccessResponse(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'generated-trace');
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withHeader('X-Trace-Id', 'incoming-trace-id');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('incoming-trace-id', $payload['trace_id']);
        self::assertSame('incoming-trace-id', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testGeneratesTraceIdWhenMissingFromRequest(): void
    {
        $middleware = new TraceIdMiddleware();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $traceId = $response->getHeaderLine('X-Trace-Id');

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $traceId);
        self::assertSame($traceId, $payload['trace_id']);
    }

    public function testDoesNotModifyPayloadWhenContentTypeIsNotJson(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'trace-test');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'text/plain');
            }
        };

        $response = $middleware->process($request, $handler);

        self::assertSame('{"status":"ok"}', (string) $response->getBody());
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testDoesNotAddTopLevelTraceIdWhenErrorPayloadPresent(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'trace-test');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode([
                    'error' => [
                        'code' => 'EK-INPUT-400',
                        'message' => 'Invalid',
                        'details' => [
                            'http' => 400,
                            'trace_id' => 'trace-test',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('error', $payload);
        self::assertArrayNotHasKey('trace_id', $payload);
        self::assertSame('trace-test', $payload['error']['details']['trace_id']);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testInjectsErrorTraceIdWhenMissing(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'trace-test');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode([
                    'error' => [
                        'code' => 'EK-INPUT-400',
                        'message' => 'Invalid',
                        'details' => [
                            'http' => 400,
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayHasKey('error', $payload);
        self::assertSame('trace-test', $payload['error']['details']['trace_id']);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testOverridesErrorTraceIdWithIncomingHeader(): void
    {
        $middleware = new TraceIdMiddleware();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withHeader('X-Trace-Id', 'incoming-trace');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode([
                    'error' => [
                        'code' => 'EK-INPUT-400',
                        'message' => 'Invalid',
                        'details' => [
                            'http' => 400,
                            'trace_id' => 'otro',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('incoming-trace', $payload['error']['details']['trace_id']);
        self::assertSame('incoming-trace', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testDoesNotModifyJsonListPayload(): void
    {
        $middleware = new TraceIdMiddleware(static fn (): string => 'trace-test');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response();
                $response->getBody()->write(json_encode(['alpha', 'beta'], JSON_THROW_ON_ERROR));

                return $response->withHeader('Content-Type', 'application/json');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['alpha', 'beta'], $payload);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }
}
