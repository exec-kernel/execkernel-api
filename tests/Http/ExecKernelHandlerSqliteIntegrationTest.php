<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class ExecKernelHandlerSqliteIntegrationTest extends TestCase
{
    private App $app;
    private PdoSessionStore $sessionStore;
    private \PDO $connection;
    private int $storeNow;

    protected function setUp(): void
    {
        [$this->app, $this->sessionStore, $this->connection] = $this->buildSqliteApp();
    }

    public function testSqliteStorePersistsAndDeletesSessions(): void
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
        self::assertNotNull($this->sessionStore->load($sessionId));

        $deleteRequest = $this->request('DELETE', '/execkernel/session/' . $sessionId);
        $deleteResponse = $this->app->handle($deleteRequest);

        self::assertSame(200, $deleteResponse->getStatusCode());
        self::assertNull($this->sessionStore->load($sessionId));
    }



    public function testStartNextAndResumeRemainConsistentWithPersistedSnapshot(): void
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
        self::assertArrayHasKey('state', $startPayload);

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
        self::assertSame('next', $nextPayload['state']['context']['step']);

        $persistedAfterNext = $this->sessionStore->load($sessionId);
        self::assertNotNull($persistedAfterNext);
        self::assertSame(2, $persistedAfterNext->state->currentNodeId);
        self::assertSame('next', $persistedAfterNext->state->context->get('step'));

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        self::assertSame(200, $resumeResponse->getStatusCode());
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($sessionId, $resumePayload['session_id']);
        self::assertSame($nextPayload['state'], $resumePayload['state']);
        self::assertSame($nextPayload['payload'], $resumePayload['payload']);
    }

    public function testDeleteIsIdempotentForSqliteStore(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $firstDelete = $this->app->handle($this->request('DELETE', '/execkernel/session/' . $sessionId));
        $firstPayload = json_decode((string) $firstDelete->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $firstDelete->getStatusCode());
        self::assertTrue($firstPayload['deleted']);

        $secondDelete = $this->app->handle($this->request('DELETE', '/execkernel/session/' . $sessionId));
        $secondPayload = json_decode((string) $secondDelete->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $secondDelete->getStatusCode());
        self::assertTrue($secondPayload['deleted']);
        self::assertSame($sessionId, $secondPayload['session_id']);
    }

    public function testNonExistentSessionIdReturnsDomain404OnResumeAndNext(): void
    {
        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => 'missing-session-id',
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $resumeResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $resumePayload['error']['code']);
        self::assertSame('Session not found.', $resumePayload['error']['message']);

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => 'missing-session-id',
            'edge_id' => 10,
        ]);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $nextResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $nextPayload['error']['code']);
        self::assertSame('Session not found.', $nextPayload['error']['message']);
    }

    public function testSqliteStoreExpiresSessionsByUpdatedAt(): void
    {
        [$app, $store, $connection] = $this->buildSqliteApp(10);

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $this->storeNow = $startPayload['state']['updated_at'] + 20;

        self::assertNull($store->load($sessionId));
    }

    public function testSqliteStoreAcceptsExactTtlBoundary(): void
    {
        [$app, $store, $connection] = $this->buildSqliteApp(10);

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $this->storeNow = $startPayload['state']['updated_at'] + 10;

        self::assertNotNull($store->load($sessionId));
    }

    public function testExpiredSessionReturnsSessionNotFoundOnResume(): void
    {
        [$app, $store, $connection] = $this->buildSqliteApp(10);

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $this->storeNow = $startPayload['state']['updated_at'] + 20;

        self::assertNull($store->load($sessionId));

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
        [$app, $store, $connection] = $this->buildSqliteApp(10);

        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $this->storeNow = $startPayload['state']['updated_at'] + 20;

        self::assertNull($store->load($sessionId));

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

    /**
     * @return array{0: App, 1: PdoSessionStore, 2: \PDO}
     */
    private function buildSqliteApp(?int $ttlSeconds = null): array
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();

        $connection = new \PDO('sqlite::memory:');
        $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $schema = (file_get_contents(dirname(__DIR__, 2) . '/database/migrations/001_create_execkernel_sessions.sql') . file_get_contents(dirname(__DIR__, 2) . '/database/migrations/002_session_conditional_persistence.sql'));
        if ($schema === false || $schema === '') {
            throw new \RuntimeException('Missing session schema for tests.');
        }
        $connection->exec($schema);

        $this->storeNow = time();
        $sessionStore = new PdoSessionStore($connection, null, $ttlSeconds, fn(): int => $this->storeNow);
        $app = createApp($engine, $loader, $sessionStore);

        return [$app, $sessionStore, $connection];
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

    private function request(string $method, string $path)
    {
        return (new ServerRequestFactory())->createServerRequest($method, $path);
    }
}
