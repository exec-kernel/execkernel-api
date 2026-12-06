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

final class ExecKernelHandlerIntegrationTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $this->app = $this->buildInMemoryApp();
    }

    public function testStartNextAndResumePersistThroughStore(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => ['foo' => 'bar'],
        ]);
        $startResponse = $this->app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
            'context' => ['step' => 'next'],
        ]);
        $nextResponse = $this->app->handle($nextRequest);

        self::assertSame(200, $nextResponse->getStatusCode());
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $nextPayload['session_id']);
        self::assertSame(2, $nextPayload['state']['current_node']);
        self::assertSame('terminal', $nextPayload['payload']['type']);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
            'lang' => 'es',
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);

        self::assertSame(200, $resumeResponse->getStatusCode());
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $resumePayload['session_id']);
        self::assertSame(2, $resumePayload['state']['current_node']);
        self::assertSame('terminal', $resumePayload['payload']['type']);
    }

    public function testStartNextAndResumeUseIncomingTraceId(): void
    {
        $traceId = 'incoming-trace-id';
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ], [
            'X-Trace-Id' => $traceId,
        ]);
        $startResponse = $this->app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);
        self::assertSame($traceId, $startPayload['trace_id']);
        self::assertSame($traceId, $startResponse->getHeaderLine('X-Trace-Id'));

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ], [
            'X-Trace-Id' => $traceId,
        ]);
        $nextResponse = $this->app->handle($nextRequest);

        self::assertSame(200, $nextResponse->getStatusCode());
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $nextPayload['session_id']);
        self::assertSame($traceId, $nextPayload['trace_id']);
        self::assertSame($traceId, $nextResponse->getHeaderLine('X-Trace-Id'));

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ], [
            'X-Trace-Id' => $traceId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);

        self::assertSame(200, $resumeResponse->getStatusCode());
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $resumePayload['session_id']);
        self::assertSame($traceId, $resumePayload['trace_id']);
        self::assertSame($traceId, $resumeResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testStartNextAndResumeGenerateTraceIdWhenMissingHeader(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);
        self::assertNotSame('', $startPayload['trace_id']);
        self::assertSame($startPayload['trace_id'], $startResponse->getHeaderLine('X-Trace-Id'));

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $nextResponse = $this->app->handle($nextRequest);

        self::assertSame(200, $nextResponse->getStatusCode());
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $nextPayload['session_id']);
        self::assertNotSame('', $nextPayload['trace_id']);
        self::assertSame($nextPayload['trace_id'], $nextResponse->getHeaderLine('X-Trace-Id'));

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);

        self::assertSame(200, $resumeResponse->getStatusCode());
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $resumePayload['session_id']);
        self::assertNotSame('', $resumePayload['trace_id']);
        self::assertSame($resumePayload['trace_id'], $resumeResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testDeleteEndpointRemovesSessionAndRejectsEmptyId(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        $deleteRequest = $this->request('DELETE', '/execkernel/session/' . $sessionId);
        $deleteResponse = $this->app->handle($deleteRequest);

        self::assertSame(200, $deleteResponse->getStatusCode());
        $deletePayload = json_decode((string) $deleteResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($deletePayload['deleted']);
        self::assertSame($sessionId, $deletePayload['session_id']);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $resumeResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $resumePayload['error']['code']);

        $invalidDeleteRequest = $this->request('DELETE', '/execkernel/session/%20');
        $invalidDeleteResponse = $this->app->handle($invalidDeleteRequest);
        $invalidDeletePayload = json_decode((string) $invalidDeleteResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $invalidDeleteResponse->getStatusCode());
        self::assertSame('EK-INPUT-400', $invalidDeletePayload['error']['code']);
    }

    public function testInvalidJsonReturnsStandardError(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/start');
        $request->getBody()->write('{invalid');
        $request->getBody()->rewind();

        $response = $this->app->handle($request->withHeader('Content-Type', 'application/json'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
    }

    public function testDeleteMissingSessionIsIdempotent(): void
    {
        $sessionId = 'missing-session';
        $deleteRequest = $this->request('DELETE', '/execkernel/session/' . $sessionId);
        $deleteResponse = $this->app->handle($deleteRequest);
        $deletePayload = json_decode((string) $deleteResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $deleteResponse->getStatusCode());
        self::assertTrue($deletePayload['deleted']);
        self::assertSame($sessionId, $deletePayload['session_id']);
        self::assertArrayHasKey('trace_id', $deletePayload);
        self::assertNotSame('', $deletePayload['trace_id']);
        self::assertSame($deletePayload['trace_id'], $deleteResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testDeleteWithoutSessionIdReturnsNotFound(): void
    {
        $deleteRequest = $this->request('DELETE', '/execkernel/session/');
        $deleteResponse = $this->app->handle($deleteRequest);
        $deletePayload = json_decode((string) $deleteResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $deleteResponse->getStatusCode());
        self::assertSame('EK-HTTP-404', $deletePayload['error']['code']);
        self::assertSame('Not Found', $deletePayload['error']['message']);
        self::assertArrayHasKey('trace_id', $deletePayload['error']['details']);
    }

    public function testExpiredSessionReturnsSessionNotFoundOnResume(): void
    {
        $now = time();
        $app = $this->buildInMemoryApp(10, static function () use (&$now): int {
            return $now;
        });

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $now += 20;

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $app->handle($resumeRequest);
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $resumeResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $resumePayload['error']['code']);
        self::assertSame('Session not found.', $resumePayload['error']['message']);
    }

    public function testExpiredSessionReturnsSessionNotFoundOnNext(): void
    {
        $now = time();
        $app = $this->buildInMemoryApp(10, static function () use (&$now): int {
            return $now;
        });

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $now += 20;

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $nextResponse = $app->handle($nextRequest);
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $nextResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $nextPayload['error']['code']);
        self::assertSame('Session not found.', $nextPayload['error']['message']);
    }

    private function buildInMemoryApp(?int $ttlSeconds = null, ?callable $timeProvider = null): App
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore([], $ttlSeconds, $timeProvider);

        return createApp($engine, $loader, $sessionStore);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonRequest(string $method, string $path, array $payload, array $headers = [])
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        $request->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();

        $request = $request->withHeader('Content-Type', 'application/json');

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }

    private function request(string $method, string $path)
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path);
    }
}
