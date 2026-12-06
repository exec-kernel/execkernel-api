<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\NullSessionStore;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class NullSessionStoreIntegrationTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new NullSessionStore();

        $this->app = createApp($engine, $loader, $sessionStore);
    }

    public function testStartWorksWithNullSessionStore(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame('', $startPayload['session_id'] ?? '');
    }

    public function testNextAndResumeReturnSessionNotFoundWithoutPersistence(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';

        self::assertNotSame('', $sessionId);

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $nextResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $nextPayload['error']['code']);
        self::assertSame('Session not found.', $nextPayload['error']['message']);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $resumeResponse->getStatusCode());
        self::assertSame('EK-SESSION-001', $resumePayload['error']['code']);
        self::assertSame('Session not found.', $resumePayload['error']['message']);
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
}
