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

final class ExecKernelSmokeTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';

        $this->app = createApp(
            (new ExecKernelFactory())->build(),
            new ArrayGraphLoader($graphPayload),
            new InMemorySessionStore(),
        );
    }

    public function testSessionLifecycleSmoke(): void
    {
        $startResponse = $this->app->handle($this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]));

        self::assertSame(200, $startResponse->getStatusCode());
        $startPayload = json_decode((string) $startResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $sessionId = $startPayload['session_id'] ?? '';
        self::assertNotSame('', $sessionId);

        $nextResponse = $this->app->handle($this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]));

        self::assertSame(200, $nextResponse->getStatusCode());
        $nextPayload = json_decode((string) $nextResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('terminal', $nextPayload['payload']['type'] ?? null);

        $resumeResponse = $this->app->handle($this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]));

        self::assertSame(200, $resumeResponse->getStatusCode());
        $resumePayload = json_decode((string) $resumeResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($sessionId, $resumePayload['session_id'] ?? null);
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
