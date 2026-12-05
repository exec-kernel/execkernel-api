<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Psr\Http\Message\ResponseInterface;
use function ExecKernelApi\Http\createApp;

final class ExecKernelRateLimitMiddlewareTest extends TestCase
{
    public function testAllowsRequestsUnderLimit(): void
    {
        $app = $this->buildApp(2, 60);

        $first = $this->resumeRequest($app, 'demo-session');
        $second = $this->resumeRequest($app, 'demo-session');

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
    }

    public function testRejectsWhenOverLimitForSameSessionId(): void
    {
        $app = $this->buildApp(1, 60);

        $first = $this->resumeRequest($app, 'demo-session');
        $second = $this->resumeRequest($app, 'demo-session');

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(429, $second->getStatusCode());

        $payload = json_decode((string) $second->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('EK-RATE-429', $payload['error']['code'] ?? null);
        self::assertSame(429, $payload['error']['details']['http'] ?? null);
        self::assertSame('demo-session', $payload['error']['details']['session_id'] ?? null);
        self::assertSame(60, $payload['error']['details']['window_seconds'] ?? null);
        self::assertSame(1, $payload['error']['details']['max_requests'] ?? null);

        $traceId = $payload['error']['details']['trace_id'] ?? null;
        self::assertIsString($traceId);
        self::assertNotSame('', $traceId);
        self::assertSame($traceId, $second->getHeaderLine('X-Trace-Id'));
    }

    public function testDoesNotBlockDifferentSessions(): void
    {
        $app = $this->buildApp(1, 60);

        $firstSession = $this->resumeRequest($app, 'demo-session');
        $otherSession = $this->resumeRequest($app, 'other-session');
        $blockedSession = $this->resumeRequest($app, 'demo-session');

        self::assertSame(200, $firstSession->getStatusCode());
        self::assertSame(200, $otherSession->getStatusCode());
        self::assertSame(429, $blockedSession->getStatusCode());
    }

    public function testPropagatesIncomingTraceIdOnRateLimitResponse(): void
    {
        $app = $this->buildApp(1, 60);

        $this->resumeRequest($app, 'demo-session', 'trace-from-client');
        $blocked = $this->resumeRequest($app, 'demo-session', 'trace-from-client');

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('trace-from-client', $blocked->getHeaderLine('X-Trace-Id'));

        $payload = json_decode((string) $blocked->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('trace-from-client', $payload['error']['details']['trace_id'] ?? null);
    }

    public function testDoesNotAffectNonTargetRoutesWhenConfigured(): void
    {
        $app = $this->buildApp(
            1,
            60,
            static fn ($request): bool => $request->getUri()->getPath() === '/execkernel/session/next',
        );

        $requestFactory = new ServerRequestFactory();
        $resumeRequest = $requestFactory->createServerRequest('POST', '/execkernel/session/resume');
        $resumeRequest->getBody()->write(json_encode([
            'session_id' => 'demo-session',
            'lang' => 'es',
        ], JSON_THROW_ON_ERROR));
        $resumeRequest->getBody()->rewind();
        $resumeRequest = $resumeRequest->withHeader('Content-Type', 'application/json');

        $first = $app->handle($resumeRequest);
        $second = $app->handle($resumeRequest);

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(200, $second->getStatusCode());
    }


    public function testInvalidBodiesDoNotConsumeQuota(): void
    {
        $app = $this->buildApp(1, 60);

        $malformed = $this->resumeRawRequest($app, '{"session_id":');
        $jsonArray = $this->resumeRawRequest($app, '[]');
        $missingSession = $this->resumeRawRequest($app, json_encode(['lang' => 'es'], JSON_THROW_ON_ERROR));

        self::assertNotSame(429, $malformed->getStatusCode());
        self::assertNotSame(429, $jsonArray->getStatusCode());
        self::assertNotSame(429, $missingSession->getStatusCode());

        $firstValid = $this->resumeRequest($app, 'demo-session');
        $blocked = $this->resumeRequest($app, 'demo-session');

        self::assertSame(200, $firstValid->getStatusCode());
        self::assertSame(429, $blocked->getStatusCode());
    }

    public function testConfiguredTargetEndpointsAreTheOnlyRateLimitedRoutes(): void
    {
        $app = $this->buildApp(1, 60, null, ['/execkernel/session/next']);

        $firstResume = $this->resumeRequest($app, 'demo-session');
        $secondResume = $this->resumeRequest($app, 'demo-session');

        self::assertSame(200, $firstResume->getStatusCode());
        self::assertSame(200, $secondResume->getStatusCode());
    }

    public function testNonSeekableBodyPreservesPayloadAndRateLimitsBySessionId(): void
    {
        $app = $this->buildApp(1, 60);

        $first = $this->resumeRequestWithNonSeekableBody($app, 'demo-session');
        $second = $this->resumeRequestWithNonSeekableBody($app, 'demo-session');

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(429, $second->getStatusCode());
    }

    private function buildApp(int $maxRequests, int $windowSeconds, ?callable $shouldApplyRateLimit = null, ?array $rateLimitTargetEndpoints = null): App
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
            'other-session' => new SessionSnapshot(
                'other-session',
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

        return createApp($engine, $loader, $sessionStore, null, $maxRequests, $windowSeconds, $shouldApplyRateLimit, $rateLimitTargetEndpoints);
    }


    private function resumeRawRequest(App $app, string $body): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume');
        $request->getBody()->write($body);
        $request->getBody()->rewind();

        return $app->handle($request->withHeader('Content-Type', 'application/json'));
    }

    private function resumeRequest(App $app, string $sessionId, ?string $traceId = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume');
        $request->getBody()->write(json_encode([
            'session_id' => $sessionId,
            'lang' => 'es',
        ], JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');

        if ($traceId !== null) {
            $request = $request->withHeader('X-Trace-Id', $traceId);
        }

        return $app->handle($request);
    }

    private function resumeRequestWithNonSeekableBody(App $app, string $sessionId): ResponseInterface
    {
        $payload = json_encode([
            'session_id' => $sessionId,
            'lang' => 'es',
        ], JSON_THROW_ON_ERROR);

        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume');
        $request = $request->withHeader('Content-Type', 'application/json');
        $request = $request->withBody($this->createNonSeekableStream($payload));

        return $app->handle($request);
    }

    private function createNonSeekableStream(string $contents): StreamInterface
    {
        return new class($contents) implements StreamInterface {
            private string $contents;
            private int $position = 0;
            private bool $detached = false;

            public function __construct(string $contents)
            {
                $this->contents = $contents;
            }

            public function __toString(): string
            {
                return $this->contents;
            }

            public function close(): void
            {
                $this->detach();
            }

            public function detach()
            {
                $this->detached = true;

                return null;
            }

            public function getSize(): ?int
            {
                return strlen($this->contents);
            }

            public function tell(): int
            {
                return $this->position;
            }

            public function eof(): bool
            {
                return $this->position >= strlen($this->contents);
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek($offset, $whence = SEEK_SET): void
            {
                throw new \RuntimeException('Stream is not seekable.');
            }

            public function rewind(): void
            {
                throw new \RuntimeException('Stream is not seekable.');
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write($string): int
            {
                throw new \RuntimeException('Stream is not writable.');
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read($length): string
            {
                $chunk = substr($this->contents, $this->position, $length);
                $this->position += strlen($chunk);

                return $chunk;
            }

            public function getContents(): string
            {
                $contents = substr($this->contents, $this->position);
                $this->position = strlen($this->contents);

                return $contents;
            }

            public function getMetadata($key = null): mixed
            {
                if ($key === null) {
                    return [];
                }

                return null;
            }
        };
    }

}
