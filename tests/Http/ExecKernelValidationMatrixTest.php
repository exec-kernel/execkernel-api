<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class ExecKernelValidationMatrixTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $this->app = $this->createAppWithFixture('demo_graph.php');
    }

    /**
     * @dataProvider startValidationMessageProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testStartValidationMessages(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', $payload);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, $message);
    }

    /**
     * @dataProvider nextValidationMessageProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testNextValidationMessages(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/next', $payload);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, $message);
    }

    /**
     * @dataProvider resumeValidationMessageProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testResumeValidationMessages(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/resume', $payload);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, $message);
    }

    /**
     * @dataProvider deleteValidationMessageProvider
     */
    public function testDeleteValidationMessages(string $path, string $message): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('DELETE', $path);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, $message);
    }

    /**
     * @dataProvider invalidJsonMessageProvider
     */
    public function testInvalidJsonPayloadMessages(string $method, string $path, string $payload): void
    {
        $request = $this->rawJsonRequest($method, $path, $payload);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, 'Invalid JSON payload');
    }

    /**
     * @dataProvider nonObjectJsonMessageProvider
     */
    public function testNonObjectJsonPayloadMessages(string $method, string $path, string $payload): void
    {
        $request = $this->rawJsonRequest($method, $path, $payload);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, 'Invalid JSON payload');
    }

    /**
     * @dataProvider invalidPayloadTraceIdProvider
     */
    public function testInvalidPayloadUsesIncomingTraceId(string $method, string $path, string $payload): void
    {
        $traceId = 'trace-test-123';
        $request = $this->rawJsonRequest($method, $path, $payload)
            ->withHeader('X-Trace-Id', $traceId);
        $response = $this->app->handle($request);

        $this->assertValidationErrorResponse($response, 'Invalid JSON payload');

        $body = $this->decodeResponse($response);
        self::assertSame($traceId, $body['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function startValidationMessageProvider(): array
    {
        return [
            'flow missing' => [
                [],
                'flow must be a non-empty string or integer',
            ],
            'flow empty string' => [
                ['flow' => '   '],
                'flow must be a non-empty string or integer',
            ],
            'flow not string or integer' => [
                ['flow' => 1.5],
                'flow must be a non-empty string or integer',
            ],
            'flow non-positive integer' => [
                ['flow' => 0],
                'flow must be a positive integer',
            ],
            'lang not string' => [
                ['flow' => 'demo-flow', 'lang' => 123],
                'lang must be a string when provided',
            ],
            'lang empty string' => [
                ['flow' => 'demo-flow', 'lang' => ' '],
                'lang must be a non-empty string when provided',
            ],
            'context not object (list)' => [
                ['flow' => 'demo-flow', 'context' => []],
                'context must be an object',
            ],
            'context not object (scalar)' => [
                ['flow' => 'demo-flow', 'context' => 'invalid'],
                'context must be an object',
            ],
            'context not object (null)' => [
                ['flow' => 'demo-flow', 'context' => null],
                'context must be an object',
            ],
            'context contains list' => [
                ['flow' => 'demo-flow', 'context' => (object) ['invalid' => ['a']]],
                'context must not contain lists',
            ],
            'context numeric key object' => [
                ['flow' => 'demo-flow', 'context' => (object) [0 => 'valor']],
                'context must be an object with string keys',
            ],
            'context unsupported value' => [
                ['flow' => 'demo-flow', 'context' => (object) ['meta' => null]],
                'context contains unsupported value',
            ],
            'context nested object' => [
                ['flow' => 'demo-flow', 'context' => (object) ['meta' => (object) ['nested' => 'x']]],
                'context must not contain nested objects',
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function nextValidationMessageProvider(): array
    {
        return [
            'session_id missing' => [
                ['edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'session_id whitespace' => [
                ['session_id' => '  ', 'edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'edge_id missing' => [
                ['session_id' => 'demo-session'],
                'edge_id must be an integer',
            ],
            'edge_id not integer' => [
                ['session_id' => 'demo-session', 'edge_id' => '10'],
                'edge_id must be an integer',
            ],
            'edge_id float' => [
                ['session_id' => 'demo-session', 'edge_id' => 10.5],
                'edge_id must be an integer',
            ],
            'edge_id boolean' => [
                ['session_id' => 'demo-session', 'edge_id' => false],
                'edge_id must be an integer',
            ],
            'edge_id null' => [
                ['session_id' => 'demo-session', 'edge_id' => null],
                'edge_id must be an integer',
            ],
            'context not object (list)' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => []],
                'context must be an object',
            ],
            'context not object (scalar)' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => 'invalid'],
                'context must be an object',
            ],
            'context not object (null)' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => null],
                'context must be an object',
            ],
            'context contains list' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => (object) ['invalid' => ['a']]],
                'context must not contain lists',
            ],
            'context numeric key object' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => (object) [0 => 'valor']],
                'context must be an object with string keys',
            ],
            'context unsupported value' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => (object) ['meta' => null]],
                'context contains unsupported value',
            ],
            'context nested object' => [
                [
                    'session_id' => 'demo-session',
                    'edge_id' => 10,
                    'context' => (object) ['meta' => (object) ['nested' => 'x']],
                ],
                'context must not contain nested objects',
            ],
            'session not found' => [
                ['session_id' => 'missing-session', 'edge_id' => 10],
                'Session not found.',
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function resumeValidationMessageProvider(): array
    {
        return [
            'session_id missing' => [
                [],
                'session_id must be a non-empty string',
            ],
            'session_id whitespace' => [
                ['session_id' => '  '],
                'session_id must be a non-empty string',
            ],
            'lang not string' => [
                ['session_id' => 'demo-session', 'lang' => 123],
                'lang must be a string when provided',
            ],
            'lang empty string' => [
                ['session_id' => 'demo-session', 'lang' => ' '],
                'lang must be a non-empty string when provided',
            ],
            'session not found' => [
                ['session_id' => 'missing-session'],
                'Session not found.',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function deleteValidationMessageProvider(): array
    {
        return [
            'session_id empty path segment' => [
                '/execkernel/session/%20',
                'session_id must be a non-empty string',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalidJsonMessageProvider(): array
    {
        return [
            'start empty body' => [
                'POST',
                '/execkernel/session/start',
                '',
            ],
            'next empty body' => [
                'POST',
                '/execkernel/session/next',
                '',
            ],
            'resume empty body' => [
                'POST',
                '/execkernel/session/resume',
                '',
            ],
            'start invalid json' => [
                'POST',
                '/execkernel/session/start',
                '{"flow":',
            ],
            'next invalid json' => [
                'POST',
                '/execkernel/session/next',
                '{"session_id":',
            ],
            'resume invalid json' => [
                'POST',
                '/execkernel/session/resume',
                '{"session_id":',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function nonObjectJsonMessageProvider(): array
    {
        return [
            'start json array' => [
                'POST',
                '/execkernel/session/start',
                '[]',
            ],
            'start json string' => [
                'POST',
                '/execkernel/session/start',
                '"hola"',
            ],
            'start json number' => [
                'POST',
                '/execkernel/session/start',
                '123',
            ],
            'start json bool' => [
                'POST',
                '/execkernel/session/start',
                'false',
            ],
            'start json null' => [
                'POST',
                '/execkernel/session/start',
                'null',
            ],
            'next json array' => [
                'POST',
                '/execkernel/session/next',
                '[]',
            ],
            'next json string' => [
                'POST',
                '/execkernel/session/next',
                '"hola"',
            ],
            'next json number' => [
                'POST',
                '/execkernel/session/next',
                '123',
            ],
            'next json bool' => [
                'POST',
                '/execkernel/session/next',
                'true',
            ],
            'next json null' => [
                'POST',
                '/execkernel/session/next',
                'null',
            ],
            'resume json array' => [
                'POST',
                '/execkernel/session/resume',
                '[]',
            ],
            'resume json string' => [
                'POST',
                '/execkernel/session/resume',
                '"hola"',
            ],
            'resume json number' => [
                'POST',
                '/execkernel/session/resume',
                '123',
            ],
            'resume json bool' => [
                'POST',
                '/execkernel/session/resume',
                'false',
            ],
            'resume json null' => [
                'POST',
                '/execkernel/session/resume',
                'null',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function invalidPayloadTraceIdProvider(): array
    {
        return [
            'start empty body with trace id' => [
                'POST',
                '/execkernel/session/start',
                '',
            ],
            'next empty body with trace id' => [
                'POST',
                '/execkernel/session/next',
                '',
            ],
            'resume empty body with trace id' => [
                'POST',
                '/execkernel/session/resume',
                '',
            ],
            'start invalid json with trace id' => [
                'POST',
                '/execkernel/session/start',
                '{"flow":',
            ],
            'next invalid json with trace id' => [
                'POST',
                '/execkernel/session/next',
                '{"session_id":',
            ],
            'resume invalid json with trace id' => [
                'POST',
                '/execkernel/session/resume',
                '{"session_id":',
            ],
            'start json array with trace id' => [
                'POST',
                '/execkernel/session/start',
                '[]',
            ],
            'start json string with trace id' => [
                'POST',
                '/execkernel/session/start',
                '"hola"',
            ],
            'start json number with trace id' => [
                'POST',
                '/execkernel/session/start',
                '123',
            ],
            'start json bool with trace id' => [
                'POST',
                '/execkernel/session/start',
                'true',
            ],
            'start json null with trace id' => [
                'POST',
                '/execkernel/session/start',
                'null',
            ],
            'next json array with trace id' => [
                'POST',
                '/execkernel/session/next',
                '[]',
            ],
            'next json string with trace id' => [
                'POST',
                '/execkernel/session/next',
                '"hola"',
            ],
            'next json number with trace id' => [
                'POST',
                '/execkernel/session/next',
                '123',
            ],
            'next json bool with trace id' => [
                'POST',
                '/execkernel/session/next',
                'false',
            ],
            'next json null with trace id' => [
                'POST',
                '/execkernel/session/next',
                'null',
            ],
            'resume json array with trace id' => [
                'POST',
                '/execkernel/session/resume',
                '[]',
            ],
            'resume json string with trace id' => [
                'POST',
                '/execkernel/session/resume',
                '"hola"',
            ],
            'resume json number with trace id' => [
                'POST',
                '/execkernel/session/resume',
                '123',
            ],
            'resume json bool with trace id' => [
                'POST',
                '/execkernel/session/resume',
                'true',
            ],
            'resume json null with trace id' => [
                'POST',
                '/execkernel/session/resume',
                'null',
            ],
        ];
    }

    private function assertValidationErrorResponse(ResponseInterface $response, string $message): void
    {
        $payload = $this->decodeResponse($response);

        $missing = $message === 'Session not found.';
        $status = $missing ? 404 : 400;
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($missing ? 'EK-SESSION-001' : 'EK-INPUT-400', $payload['error']['code']);
        self::assertSame($message, $payload['error']['message']);
        self::assertSame($status, $payload['error']['details']['http']);
        self::assertArrayHasKey('trace_id', $payload['error']['details']);
        self::assertSame($payload['error']['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonRequest(string $method, string $path, array $payload): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        $json = $payload === []
            ? '{}'
            : json_encode($payload, JSON_THROW_ON_ERROR);
        $request->getBody()->write($json);
        $request->getBody()->rewind();

        return $request->withHeader('Content-Type', 'application/json');
    }

    private function rawJsonRequest(string $method, string $path, string $payload): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        $request->getBody()->write($payload);
        $request->getBody()->rewind();

        return $request->withHeader('Content-Type', 'application/json');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function decodeResponse(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function createAppWithFixture(string $fixtureFile): App
    {
        $graphPayload = require __DIR__ . '/Fixtures/' . $fixtureFile;
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        return createApp($engine, $loader, $sessionStore);
    }
}
