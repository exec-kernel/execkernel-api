<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernelApi\Http\Middleware\ExecKernelErrorHandler;
use ExecKernelApi\Http\Middleware\ExecKernelErrorMapper;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\CallableResolver;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ExecKernelErrorHandlerTest extends TestCase
{
    /**
     * @return array{0: ResponseInterface, 1: array<string, mixed>}
     */
    private function handleError(
        ServerRequestInterface $request,
        \Throwable $exception,
        ?ExecKernelErrorMapper $errorMapper = null,
    ): array {
        $handler = new ExecKernelErrorHandler(new CallableResolver(), new ResponseFactory(), null, null, $errorMapper);

        $response = $handler($request, $exception, true, false, false);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return [$response, $payload];
    }

    public function testUsesHeaderTraceIdWhenAttributePresent(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withAttribute('trace_id', 'trace-attribute')
            ->withHeader('X-Trace-Id', 'trace-header');

        [$response, $payload] = $this->handleError($request, new \RuntimeException('Boom'));

        self::assertSame('trace-header', $payload['error']['details']['trace_id']);
        self::assertSame('trace-header', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testUsesAttributeTraceIdWhenHeaderMissing(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withAttribute('trace_id', 'trace-attribute');

        [$response, $payload] = $this->handleError($request, new \RuntimeException('Boom'));

        self::assertSame('trace-attribute', $payload['error']['details']['trace_id']);
        self::assertSame('trace-attribute', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testNotFoundExceptionUsesStandardMessage(): void
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/missing')
            ->withAttribute('trace_id', 'trace-missing');

        $exception = new HttpNotFoundException($request);

        [$response, $payload] = $this->handleError($request, $exception);

        self::assertSame('EK-FLOW-404', $payload['error']['code']);
        self::assertSame('Not Found', $payload['error']['message']);
        self::assertSame(404, $payload['error']['details']['http']);
        self::assertSame('trace-missing', $payload['error']['details']['trace_id']);
        self::assertSame('trace-missing', $response->getHeaderLine('X-Trace-Id'));

    }

    public function testFallsBackToMinimalPayloadWhenJsonEncodingFails(): void
    {
        $invalidMessage = "\xB1\x31";

        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withAttribute('trace_id', 'trace-fallback');

        [$response, $payload] = $this->handleError($request, new \InvalidArgumentException($invalidMessage));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('EK-ENGINE-500', $payload['error']['code']);
        self::assertSame('Unexpected error', $payload['error']['message']);
        self::assertSame(500, $payload['error']['details']['http']);
        self::assertSame('trace-fallback', $payload['error']['details']['trace_id']);
        self::assertSame('trace-fallback', $response->getHeaderLine('X-Trace-Id'));
    }
}
