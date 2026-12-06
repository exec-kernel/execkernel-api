<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AppDemoTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        $previous = getenv('EXECKERNEL_DEMO_BOOTSTRAP');
        putenv('EXECKERNEL_DEMO_BOOTSTRAP=1');
        try {
            $this->app = require __DIR__ . '/../../src/Http/app_demo.php';
        } finally {
            putenv($previous === false ? 'EXECKERNEL_DEMO_BOOTSTRAP' : 'EXECKERNEL_DEMO_BOOTSTRAP=' . $previous);
        }
    }

    /**
     * @return iterable<string, array{0: array<string, string>}>
     */
    public static function resumePayloadProvider(): iterable
    {
        yield 'without lang' => [[
            'session_id' => 'demo-session',
        ]];

        yield 'with lang' => [[
            'session_id' => 'demo-session',
            'lang' => 'es',
        ]];
    }

    /**
     * @dataProvider resumePayloadProvider
     *
     * @param array<string, string> $payload
     */
    public function testResumeDemoSessionReturnsSnapshot(array $payload): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume');
        $request->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
        $request->getBody()->rewind();
        $request = $request->withHeader('Content-Type', 'application/json');

        $response = $this->app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('demo-session', $body['session_id']);
        self::assertArrayHasKey('state', $body);
        self::assertArrayHasKey('payload', $body);
        self::assertSame(
            ($payload['lang'] ?? 'en') === 'en' ? 'Welcome to ExecKernel' : 'Bienvenido a ExecKernel',
            $body['payload']['title'],
        );
        self::assertArrayHasKey('trace_id', $body);
        self::assertSame($body['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }
}
