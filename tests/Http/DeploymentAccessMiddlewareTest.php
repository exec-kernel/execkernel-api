<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernelApi\Http\Middleware\DeploymentAccessMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class DeploymentAccessMiddlewareTest extends TestCase
{
    private const TOKEN = 'unit-test-token-for-deployment-0123456789';

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    public function testMissingAndInvalidTokenAreRejectedWithTrace(): void
    {
        $middleware = new DeploymentAccessMiddleware(self::TOKEN);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start')->withHeader('X-Trace-Id', 'trace-test');
        foreach ([$request, $request->withHeader('Authorization', 'Bearer invalid')] as $candidate) {
            $response = $middleware->process($candidate, $this->handler());
            self::assertSame(401, $response->getStatusCode());
            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('EK-API-003', $body['error']['code']);
            self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
            self::assertSame('trace-test', $body['error']['details']['trace_id']);
        }
    }

    public function testAuthenticatedRequestPassesThrough(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start')->withHeader('Authorization', 'Bearer ' . self::TOKEN);
        self::assertSame(200, (new DeploymentAccessMiddleware(self::TOKEN))->process($request, $this->handler())->getStatusCode());
    }

    public function testHealthIsAccessibleButMetricsRemainPrivate(): void
    {
        $factory = new ServerRequestFactory();
        $middleware = new DeploymentAccessMiddleware(self::TOKEN);
        self::assertSame(200, $middleware->process($factory->createServerRequest('GET', '/healthz'), $this->handler())->getStatusCode());
        self::assertSame(401, $middleware->process($factory->createServerRequest('POST', '/healthz'), $this->handler())->getStatusCode());
        $metrics = $factory->createServerRequest('GET', '/internal/metrics')->withHeader('Authorization', 'Bearer ' . self::TOKEN);
        self::assertSame(404, $middleware->process($metrics, $this->handler())->getStatusCode());
    }
}
