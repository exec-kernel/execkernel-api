<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use function ExecKernelApi\Http\createApp;

final class ExecKernelApiContractTest extends TestCase
{
    private App $app;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../src/Http/bootstrap.php';
        $this->app = $this->createAppWithFixture('demo_graph.php');
    }

    public function testInspectReturnsOnlyGraphStructureAndLabels(): void
    {
        $response = $this->app->handle($this->jsonRequest('POST', '/execkernel/graph/inspect', ['flow' => 'demo-flow']));
        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeResponse($response);
        self::assertSame([['id' => 1, 'isTerminal' => false], ['id' => 2, 'isTerminal' => true]], $body['nodes']);
        self::assertSame([['id' => 10, 'fromNode' => 1, 'toNode' => 2]], $body['edges']);
        self::assertSame([['edgeId' => 10, 'lang' => 'es', 'text' => 'Continuar con la demo', 'description' => null, 'extras' => null]], $body['labels']);
        self::assertSame(['nodes', 'edges', 'labels', 'trace_id'], array_keys($body));
        $this->assertTraceIdPresent($body, $response);
    }

    public function testInspectRejectsInvalidFlow(): void
    {
        $response = $this->app->handle($this->jsonRequest('POST', '/execkernel/graph/inspect', ['flow' => 0]));
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'flow must be a positive integer', 400);
    }

    public function testInspectUnknownFlowUsesExistingErrorContract(): void
    {
        $response = $this->app->handle($this->jsonRequest('POST', '/execkernel/graph/inspect', ['flow' => 'unknown-flow']));
        self::assertSame(404, $response->getStatusCode());
        $body = $this->decodeResponse($response);
        self::assertSame('EK-API-004', $body['error']['code']);
        $this->assertErrorTraceIdPresent($body['error'], $response);
    }

    public function testStartUnknownArrayGraphUsesNotFoundContract(): void
    {
        $response = $this->app->handle($this->jsonRequest('POST', '/execkernel/session/start', ['flow' => 'unknown-flow']));
        $this->assertErrorResponse($response, 'EK-API-004', 'Flow not found.', 404);
    }

    public function testStatusReflectsPersistedNodeWithoutChangingSession(): void
    {
        $start = $this->decodeResponse($this->app->handle($this->jsonRequest('POST', '/execkernel/session/start', ['flow' => 'demo-flow'])));
        $sessionId = $start['session_id'];
        $statusRequest = (new ServerRequestFactory())->createServerRequest('GET', '/execkernel/sessions/' . $sessionId . '/status');
        $status = $this->app->handle($statusRequest);
        self::assertSame(200, $status->getStatusCode());
        $body = $this->decodeResponse($status);
        self::assertSame($sessionId, $body['session_id']);
        self::assertSame(1, $body['current_node']);
        self::assertSame('active', $body['node_status']);
        self::assertArrayNotHasKey('logs_tail', $body);
        $this->assertTraceIdPresent($body, $status);

        $next = $this->app->handle($this->jsonRequest('POST', '/execkernel/session/next', ['session_id' => $sessionId, 'edge_id' => 10]));
        self::assertSame(200, $next->getStatusCode());
        $nextBody = $this->decodeResponse($next);
        $status = $this->app->handle($statusRequest);
        $body = $this->decodeResponse($status);
        self::assertSame(2, $body['current_node']);
        self::assertSame('terminal', $body['node_status']);

        $resume = $this->decodeResponse($this->app->handle($this->jsonRequest('POST', '/execkernel/session/resume', ['session_id' => $sessionId])));
        self::assertSame($nextBody['state'], $resume['state']);
        self::assertSame($nextBody['payload'], $resume['payload']);
        $this->app->handle((new ServerRequestFactory())->createServerRequest('DELETE', '/execkernel/session/' . $sessionId));
        $this->assertErrorResponse($this->app->handle($statusRequest), 'EK-SESSION-001', 'Session not found.', 404);
    }

    public function testStatusRejectsUnknownSession(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/execkernel/sessions/missing-session/status');
        $this->assertErrorResponse($this->app->handle($request), 'EK-SESSION-001', 'Session not found.', 404);
    }

    public function testStartResponseMatchesDocumentationExample(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $payload['session_id']);
        $this->assertTraceIdPresent($payload, $response);

        $state = $payload['state'];
        self::assertSame(1001, $state['flow_id']);
        self::assertSame(1, $state['current_node']);
        self::assertSame([], $state['context']);
        self::assertSame(['edges' => [], 'nodes' => [1], 'overflow_policy' => 'preserve'], $state['history']);
        self::assertIsInt($state['created_at']);
        self::assertIsInt($state['updated_at']);
        self::assertIsInt($state['last_transition_at']);
        self::assertSame($state['created_at'], $state['updated_at']);
        self::assertSame($state['created_at'], $state['last_transition_at']);
        self::assertNull($state['graph_version']);
        self::assertNull($state['dsl_version']);

        self::assertSame($this->expectedNodePayload(), $payload['payload']);
    }

    public function testStartUsesDefaultLangWhenMissing(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
        ]);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->expectedNodePayload(), $payload['payload']);
    }

    public function testStartUsesRequestedLangWhenProvided(): void
    {
        $app = $this->createAppWithFixture('multi_lang_graph.php');
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'multi-lang-flow',
            'lang' => 'en',
        ]);

        $response = $app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($this->expectedNodePayloadEn(), $payload['payload']);
    }

    public function testStartAcceptsNumericFlowId(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 1001,
            'lang' => 'es',
        ]);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1001, $payload['state']['flow_id']);
        self::assertSame($this->expectedNodePayload(), $payload['payload']);
    }

    public function testStartReusesIncomingTraceId(): void
    {
        $traceId = 'trace-start-123';
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($traceId, $payload['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testNextAndResumeResponsesMatchDocumentationExample(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
            'context' => ['step' => 'next'],
        ]);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = $this->decodeResponse($nextResponse);

        self::assertSame(200, $nextResponse->getStatusCode());
        self::assertSame($sessionId, $nextPayload['session_id']);
        $this->assertTraceIdPresent($nextPayload, $nextResponse);
        self::assertSame(2, $nextPayload['state']['current_node']);
        self::assertSame(['step' => 'next'], $nextPayload['state']['context']);
        self::assertSame(['edges' => [10], 'nodes' => [1, 2], 'overflow_policy' => 'preserve'], $nextPayload['state']['history']);
        self::assertSame($this->expectedTerminalPayload(), $nextPayload['payload']);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
            'lang' => 'es',
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = $this->decodeResponse($resumeResponse);

        self::assertSame(200, $resumeResponse->getStatusCode());
        self::assertSame($sessionId, $resumePayload['session_id']);
        $this->assertTraceIdPresent($resumePayload, $resumeResponse);
        self::assertSame(2, $resumePayload['state']['current_node']);
        self::assertSame(['edges' => [10], 'nodes' => [1, 2], 'overflow_policy' => 'preserve'], $resumePayload['state']['history']);
        self::assertSame($this->expectedTerminalPayload(), $resumePayload['payload']);
    }

    public function testNextAcceptsObjectContext(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
            'context' => (object) ['step' => 'next'],
        ]);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = $this->decodeResponse($nextResponse);

        self::assertSame(200, $nextResponse->getStatusCode());
        self::assertSame(['step' => 'next'], $nextPayload['state']['context']);
    }

    public function testNextRejectsNestedListContext(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
            'context' => (object) [
                'invalid' => ['a', 'b'],
            ],
        ]);
        $nextResponse = $this->app->handle($nextRequest);

        $this->assertErrorResponse($nextResponse, 'EK-INPUT-400', 'context must not contain lists', 400);
    }

    public function testNextUsesDefaultLangWhenMissing(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = $this->decodeResponse($nextResponse);

        self::assertSame(200, $nextResponse->getStatusCode());
        self::assertSame($this->expectedTerminalPayload(), $nextPayload['payload']);
    }

    public function testNextAndResumeReuseStoredLangWhenMissing(): void
    {
        $app = $this->createAppWithFixture('multi_lang_graph.php');
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'multi-lang-flow',
            'lang' => 'en',
        ]);
        $startResponse = $app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $nextResponse = $app->handle($nextRequest);
        $nextPayload = $this->decodeResponse($nextResponse);

        self::assertSame(200, $nextResponse->getStatusCode());
        self::assertSame($this->expectedTerminalPayloadEn(), $nextPayload['payload']);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $app->handle($resumeRequest);
        $resumePayload = $this->decodeResponse($resumeResponse);

        self::assertSame(200, $resumeResponse->getStatusCode());
        self::assertSame($this->expectedTerminalPayloadEn(), $resumePayload['payload']);
    }
    public function testResumeUsesDefaultLangWhenMissing(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = $this->decodeResponse($resumeResponse);

        self::assertSame(200, $resumeResponse->getStatusCode());
        self::assertSame($this->expectedNodePayload(), $resumePayload['payload']);
    }

    public function testNextReusesIncomingTraceIdOnSuccess(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $traceId = 'trace-next-200';
        $nextRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
            'context' => ['step' => 'next'],
        ])->withHeader('X-Trace-Id', $traceId);
        $nextResponse = $this->app->handle($nextRequest);
        $nextPayload = $this->decodeResponse($nextResponse);

        self::assertSame(200, $nextResponse->getStatusCode());
        self::assertSame($traceId, $nextPayload['trace_id']);
        self::assertSame($traceId, $nextResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testResumeReusesIncomingTraceIdOnSuccess(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $traceId = 'trace-resume-200';
        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
            'lang' => 'es',
        ])->withHeader('X-Trace-Id', $traceId);
        $resumeResponse = $this->app->handle($resumeRequest);
        $resumePayload = $this->decodeResponse($resumeResponse);

        self::assertSame(200, $resumeResponse->getStatusCode());
        self::assertSame($traceId, $resumePayload['trace_id']);
        self::assertSame($traceId, $resumeResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testUnknownRouteReturnsHttp404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/unknown');

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-HTTP-404', $payload['error']['code']);
        self::assertSame('Not Found', $payload['error']['message']);
        $this->assertErrorTraceIdPresent($payload['error'], $response);
    }

    public function testUnknownRouteReusesIncomingTraceId(): void
    {
        $traceId = 'trace-unknown-404';
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/unknown')
            ->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-HTTP-404', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testStartValidationErrorMatchesDocumentationExample(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => '',
        ]);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'flow must be a non-empty string or integer', 400);
    }

    public function testStartValidationErrorReusesIncomingTraceId(): void
    {
        $traceId = 'trace-start-invalid-400';
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => '',
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * Public error contract.
     */
    public function testStartUnknownFlowReturnsDomain404(): void
    {
        $loader = new class() implements GraphLoaderInterface {
            public function load(string|int $graphCode): \ExecKernel\Domain\Graph\Graph
            {
                throw new FlowNotFoundException((string) $graphCode);
            }
        };
        $app = $this->createAppWithLoader($loader);

        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'missing-flow',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-API-004', 'Flow not found.', 404);
    }

    /**
     * @dataProvider startValidationProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testStartValidationErrors(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', $payload);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', $message, 400);
    }

    /**
     * @dataProvider documentedValidationMessageProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testDocumentedValidationMessagesPreserveTraceId(
        string $method,
        string $path,
        array $payload,
        string $message,
    ): void {
        $traceId = 'trace-validation-docs';
        $request = $this->jsonRequest($method, $path, $payload)
            ->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payloadBody = $this->decodeResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payloadBody['error']['code']);
        self::assertSame($message, $payloadBody['error']['message']);
        self::assertSame($traceId, $payloadBody['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @dataProvider invalidJsonPayloadProvider
     */
    public function testInvalidJsonPayloads(string $path, string $payload): void
    {
        $request = $this->rawJsonRequest('POST', $path, $payload);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'Invalid JSON payload', 400);
    }

    /**
     * @dataProvider invalidJsonPayloadProvider
     */
    public function testInvalidJsonPayloadsReuseIncomingTraceId(string $path, string $payload): void
    {
        $traceId = 'trace-invalid-json-payload';
        $request = $this->rawJsonRequest('POST', $path, $payload)
            ->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payloadBody = $this->decodeResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payloadBody['error']['code']);
        self::assertSame('Invalid JSON payload', $payloadBody['error']['message']);
        self::assertSame($traceId, $payloadBody['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @dataProvider nonObjectJsonPayloadProvider
     */
    public function testNonObjectJsonPayloads(string $path, string $payload): void
    {
        $request = $this->rawJsonRequest('POST', $path, $payload);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'Invalid JSON payload', 400);
    }

    public function testStartAcceptsEmptyObjectContext(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => (object) [],
        ]);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $payload['state']['context']);
    }

    public function testStartNormalizesNestedObjectContext(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
            'context' => (object) [
                'profile' => (object) [
                    'name' => 'Ada',
                    'meta' => (object) ['age' => 31],
                ],
            ],
        ]);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'context must not contain nested objects', 400);
    }

    public function testStartRejectsNestedListContext(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'context' => (object) [
                'invalid' => ['a', 'b'],
            ],
        ]);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'context must not contain lists', 400);
    }

    /**
     * @dataProvider nextValidationProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testNextValidationErrors(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/next', $payload);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', $message, 400);
    }

    public function testNextSessionNotFound(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => 'missing-session',
            'edge_id' => 10,
        ]);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-SESSION-001', 'Session not found.', 404);
    }

    public function testNextMissingSessionReusesIncomingTraceId(): void
    {
        $traceId = 'trace-next-missing-400';
        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => 'missing-session',
            'edge_id' => 10,
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-SESSION-001', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testNextEdgeNotFoundError(): void
    {
        $app = $this->createAppWithFixture('edge_error_graph.php');
        $sessionId = $this->startEdgeErrorFlowSession($app);

        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 999,
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-SEC-NAV-001', 'Edge not found.', 400);
    }

    public function testNextEdgeNotAllowedFromNodeReturnsNavigationError(): void
    {
        $app = $this->createAppWithFixture('edge_error_graph.php');
        $sessionId = $this->startEdgeErrorFlowSession($app);

        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 20,
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-SEC-NAV-001', 'Invalid edge for the current node.', 400);
    }

    public function testNextEdgeInvalidForCurrentNodeReturnsNavigationError(): void
    {
        $app = $this->createAppWithFixture('edge_error_graph.php');
        $sessionId = $this->startEdgeErrorFlowSession($app);

        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 30,
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-SEC-NAV-001', 'Invalid edge for the current node.', 400);
    }

    public function testNextEdgeReuseReturnsCycleError(): void
    {
        $app = $this->createAppWithFixture('error_graph.php');
        $sessionId = $this->startErrorFlowSession($app);

        $firstRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 10,
        ]);
        $firstResponse = $app->handle($firstRequest);

        self::assertSame(200, $firstResponse->getStatusCode());

        $secondRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 20,
        ]);
        $secondResponse = $app->handle($secondRequest);

        self::assertSame(200, $secondResponse->getStatusCode());

        $thirdRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 21,
        ]);
        $thirdResponse = $app->handle($thirdRequest);

        self::assertSame(200, $thirdResponse->getStatusCode());

        $fourthRequest = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 20,
        ]);

        $fourthResponse = $app->handle($fourthRequest);
        $this->assertErrorResponse($fourthResponse, 'EK-SEC-CYC-001', 'Edge repeated in the session.', 409);
    }

    public function testNextEdgeRuleBlockedReturnsForbiddenError(): void
    {
        $app = $this->createAppWithFixture('error_graph.php');
        $sessionId = $this->startErrorFlowSession($app);

        $request = $this->jsonRequest('POST', '/execkernel/session/next', [
            'session_id' => $sessionId,
            'edge_id' => 30,
            'context' => ['allow' => false],
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-SEC-NAV-002', 'Edge blocked by security conditions.', 403);
    }

    public function testStartSerializationErrorReturnsEngine500(): void
    {
        $app = $this->createAppWithFixture('serialization_error_graph.php');

        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'serialization-error-flow',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-ENGINE-500', 'Unexpected error', 500);
    }

    /**
     * @dataProvider resumeValidationProvider
     *
     * @param array<string, mixed> $payload
     */
    public function testResumeValidationErrors(array $payload, string $message): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/resume', $payload);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', $message, 400);
    }

    public function testResumeSessionNotFound(): void
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => 'missing-session',
        ]);

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-SESSION-001', 'Session not found.', 404);
    }

    public function testResumeMissingSessionReusesIncomingTraceId(): void
    {
        $traceId = 'trace-resume-missing-400';
        $request = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => 'missing-session',
        ])->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-SESSION-001', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * Public error contract.
     */
    public function testResumeUnknownNodeReturnsSelection404(): void
    {
        $graphPayload = require __DIR__ . '/Fixtures/demo_graph.php';
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();
        $app = createApp($engine, $loader, $sessionStore);

        $state = new SessionState(
            $graphPayload['graph_code'],
            999,
            new Context([]),
            new History([], [999]),
            123,
            123,
            123,
            flowId: $graphPayload['graph_id'] ?? null,
        );
        $sessionStore->save(new SessionSnapshot('missing-node-session', $state, 'es'));

        $request = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => 'missing-node-session',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $this->assertErrorResponse($response, 'EK-SELECT-002', 'Target node does not match.', 404);
    }

    public function testDeleteValidationError(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/%20',
        );

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-INPUT-400', 'session_id must be a non-empty string', 400);
    }

    public function testDeleteValidationErrorReusesIncomingTraceId(): void
    {
        $traceId = 'trace-delete-invalid-400';
        $request = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/%20',
        )->withHeader('X-Trace-Id', $traceId);

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertSame($traceId, $payload['error']['details']['trace_id']);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testDeleteEmptyPathReturnsHttp404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/',
        );

        $response = $this->app->handle($request);
        $this->assertErrorResponse($response, 'EK-HTTP-404', 'Not Found', 404);
    }

    public function testDeleteEmptyPathReturnsHttp404WithHttp(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/',
        );

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-HTTP-404', $payload['error']['code']);
        self::assertSame('Not Found', $payload['error']['message']);
        self::assertSame(404, $payload['error']['details']['http']);
    }

    public function testDeleteEmptyPathReturnsHttp404WithTraceId(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/',
        );

        $response = $this->app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-HTTP-404', $payload['error']['code']);
        self::assertSame('Not Found', $payload['error']['message']);
        $this->assertErrorTraceIdPresent($payload['error'], $response);
    }

    public function testDeleteRemovesSessionAndPreventsResume(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $deleteRequest = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/' . $sessionId,
        );
        $deleteResponse = $this->app->handle($deleteRequest);
        $deletePayload = $this->decodeResponse($deleteResponse);

        self::assertSame(200, $deleteResponse->getStatusCode());
        self::assertTrue($deletePayload['deleted']);
        self::assertSame($sessionId, $deletePayload['session_id']);
        $this->assertTraceIdPresent($deletePayload, $deleteResponse);

        $resumeRequest = $this->jsonRequest('POST', '/execkernel/session/resume', [
            'session_id' => $sessionId,
        ]);
        $resumeResponse = $this->app->handle($resumeRequest);
        $this->assertErrorResponse($resumeResponse, 'EK-SESSION-001', 'Session not found.', 404);
    }

    public function testDeleteReusesIncomingTraceId(): void
    {
        $startRequest = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'demo-flow',
            'lang' => 'es',
        ]);
        $startResponse = $this->app->handle($startRequest);
        $startPayload = $this->decodeResponse($startResponse);
        $sessionId = $startPayload['session_id'];

        $traceId = 'trace-delete-456';
        $deleteRequest = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/' . $sessionId,
        )->withHeader('X-Trace-Id', $traceId);

        $deleteResponse = $this->app->handle($deleteRequest);
        $deletePayload = $this->decodeResponse($deleteResponse);

        self::assertSame(200, $deleteResponse->getStatusCode());
        self::assertSame($traceId, $deletePayload['trace_id']);
        self::assertSame($traceId, $deleteResponse->getHeaderLine('X-Trace-Id'));
    }

    public function testDeleteMissingSessionIsIdempotent(): void
    {
        $app = $this->createAppWithFixture('demo_graph.php');
        $sessionId = 'missing-session';
        $deleteRequest = (new ServerRequestFactory())->createServerRequest(
            'DELETE',
            '/execkernel/session/' . $sessionId,
        );

        $deleteResponse = $app->handle($deleteRequest);
        $deletePayload = $this->decodeResponse($deleteResponse);

        self::assertSame(200, $deleteResponse->getStatusCode());
        self::assertTrue($deletePayload['deleted']);
        self::assertSame($sessionId, $deletePayload['session_id']);
        $this->assertTraceIdPresent($deletePayload, $deleteResponse);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function decodeResponse(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertTraceIdPresent(array $payload, ResponseInterface $response): void
    {
        self::assertArrayHasKey('trace_id', $payload);
        self::assertSame($payload['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    /**
     * @param array<string, mixed> $error
     */
    private function assertErrorTraceIdPresent(array $error, ResponseInterface $response): void
    {
        self::assertArrayHasKey('details', $error);
        self::assertArrayHasKey('trace_id', $error['details']);
        self::assertSame($error['details']['trace_id'], $response->getHeaderLine('X-Trace-Id'));
    }

    private function assertErrorResponse(
        ResponseInterface $response,
        string $code,
        string $message,
        int $http,
    ): void {
        $payload = $this->decodeResponse($response);

        self::assertSame($http, $response->getStatusCode());
        self::assertArrayNotHasKey('trace_id', $payload);
        self::assertSame($code, $payload['error']['code']);
        self::assertSame($message, $payload['error']['message']);
        self::assertSame($http, $payload['error']['details']['http']);
        $this->assertErrorTraceIdPresent($payload['error'], $response);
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

    private function createAppWithFixture(string $fixtureFile): App
    {
        $graphPayload = require __DIR__ . '/Fixtures/' . $fixtureFile;
        $loader = new ArrayGraphLoader($graphPayload);
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        return createApp($engine, $loader, $sessionStore);
    }

    private function createAppWithLoader(GraphLoaderInterface $loader): App
    {
        $engine = (new ExecKernelFactory())->build();
        $sessionStore = new InMemorySessionStore();

        return createApp($engine, $loader, $sessionStore);
    }

    private function startErrorFlowSession(App $app): string
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'error-flow',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());

        return $payload['session_id'];
    }

    private function startEdgeErrorFlowSession(App $app): string
    {
        $request = $this->jsonRequest('POST', '/execkernel/session/start', [
            'flow' => 'edge-error-flow',
            'lang' => 'es',
        ]);

        $response = $app->handle($request);
        $payload = $this->decodeResponse($response);

        self::assertSame(200, $response->getStatusCode());

        return $payload['session_id'];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidJsonPayloadProvider(): array
    {
        return [
            'start empty body' => ['/execkernel/session/start', ''],
            'next empty body' => ['/execkernel/session/next', ''],
            'resume empty body' => ['/execkernel/session/resume', ''],
            'start malformed json' => ['/execkernel/session/start', '{"flow":'],
            'next malformed json' => ['/execkernel/session/next', '{"session_id":'],
            'resume malformed json' => ['/execkernel/session/resume', '{"session_id":'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function documentedValidationMessageProvider(): array
    {
        return [
            'start flow missing' => [
                'POST',
                '/execkernel/session/start',
                [],
                'flow must be a non-empty string or integer',
            ],
            'start lang invalid' => [
                'POST',
                '/execkernel/session/start',
                ['flow' => 'demo-flow', 'lang' => 123],
                'lang must be a string when provided',
            ],
            'start context invalid' => [
                'POST',
                '/execkernel/session/start',
                ['flow' => 'demo-flow', 'context' => []],
                'context must be an object',
            ],
            'next session_id missing' => [
                'POST',
                '/execkernel/session/next',
                ['edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'next edge_id missing' => [
                'POST',
                '/execkernel/session/next',
                ['session_id' => 'demo-session'],
                'edge_id must be an integer',
            ],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function nonObjectJsonPayloadProvider(): array
    {
        return [
            'start array' => ['/execkernel/session/start', '[]'],
            'start string' => ['/execkernel/session/start', '"hola"'],
            'start number' => ['/execkernel/session/start', '123'],
            'next array' => ['/execkernel/session/next', '[]'],
            'next string' => ['/execkernel/session/next', '"hola"'],
            'next number' => ['/execkernel/session/next', '123'],
            'resume array' => ['/execkernel/session/resume', '[]'],
            'resume string' => ['/execkernel/session/resume', '"hola"'],
            'resume number' => ['/execkernel/session/resume', '123'],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function startValidationProvider(): array
    {
        return [
            'flow missing' => [
                [],
                'flow must be a non-empty string or integer',
            ],
            'flow invalid type' => [
                ['flow' => ['demo-flow']],
                'flow must be a non-empty string or integer',
            ],
            'flow empty string' => [
                ['flow' => ''],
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
            'context scalar' => [
                ['flow' => 'demo-flow', 'context' => 'invalid'],
                'context must be an object',
            ],
            'context not object' => [
                ['flow' => 'demo-flow', 'context' => ['not-object']],
                'context must be an object',
            ],
            'context empty list' => [
                ['flow' => 'demo-flow', 'context' => []],
                'context must be an object',
            ],
            'context numeric key object' => [
                ['flow' => 'demo-flow', 'context' => (object) [0 => 'valor']],
                'context must be an object with string keys',
            ],
            'context unsupported value' => [
                ['flow' => 'demo-flow', 'context' => (object) ['meta' => null]],
                'context contains unsupported value',
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function nextValidationProvider(): array
    {
        return [
            'session_id missing' => [
                ['edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'session_id not string' => [
                ['session_id' => 123, 'edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'session_id empty string' => [
                ['session_id' => ' ', 'edge_id' => 10],
                'session_id must be a non-empty string',
            ],
            'edge_id not integer' => [
                ['session_id' => 'demo-session', 'edge_id' => '10'],
                'edge_id must be an integer',
            ],
            'edge_id boolean' => [
                ['session_id' => 'demo-session', 'edge_id' => false],
                'edge_id must be an integer',
            ],
            'context not object' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => ['not-object']],
                'context must be an object',
            ],
            'context scalar' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => 'invalid'],
                'context must be an object',
            ],
            'context empty list' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => []],
                'context must be an object',
            ],
            'context numeric key object' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => (object) [0 => 'valor']],
                'context must be an object with string keys',
            ],
            'context unsupported value' => [
                ['session_id' => 'demo-session', 'edge_id' => 10, 'context' => (object) ['meta' => null]],
                'context contains unsupported value',
            ],
        ];
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function resumeValidationProvider(): array
    {
        return [
            'session_id missing' => [
                [],
                'session_id must be a non-empty string',
            ],
            'session_id not string' => [
                ['session_id' => 123],
                'session_id must be a non-empty string',
            ],
            'session_id empty string' => [
                ['session_id' => ' '],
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedNodePayload(): array
    {
        return [
            'type' => 'node',
            'node_id' => 1,
            'title' => 'Bienvenido a ExecKernel',
            'subtitle' => 'Demo mínima',
            'description' => 'Elige una opción para avanzar al nodo terminal.',
            'extras' => null,
            'edges' => [
                [
                    'id' => 10,
                    'from' => 1,
                    'to' => 2,
                    'labels' => [
                        [
                            'text' => 'Continuar con la demo',
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                    'enabled' => true,
                    'disabled_reason' => null,
                    'availability' => 'available',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedTerminalPayload(): array
    {
        return [
            'type' => 'terminal',
            'node_id' => 2,
            'title' => 'Fin del flujo',
            'subtitle' => 'Nodo terminal',
            'description' => 'Aquí se devuelve un output final.',
            'extras' => null,
            'outputs' => [
                [
                    'type' => 'content',
                    'url' => null,
                    'label' => 'Mensaje final',
                    'open_behavior' => null,
                    'lang' => 'es',
                    'content' => 'Gracias por probar la demo de ExecKernel.',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedNodePayloadEn(): array
    {
        return [
            'type' => 'node',
            'node_id' => 1,
            'title' => 'Welcome to ExecKernel',
            'subtitle' => 'Minimal demo',
            'description' => 'Choose an option to reach the terminal node.',
            'extras' => null,
            'edges' => [
                [
                    'id' => 10,
                    'from' => 1,
                    'to' => 2,
                    'labels' => [
                        [
                            'text' => 'Continue with the demo',
                            'description' => null,
                            'extras' => null,
                        ],
                    ],
                    'enabled' => true,
                    'disabled_reason' => null,
                    'availability' => 'available',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expectedTerminalPayloadEn(): array
    {
        return [
            'type' => 'terminal',
            'node_id' => 2,
            'title' => 'End of the flow',
            'subtitle' => 'Terminal node',
            'description' => 'A final output is returned here.',
            'extras' => null,
            'outputs' => [
                [
                    'type' => 'content',
                    'url' => null,
                    'label' => 'Final message',
                    'open_behavior' => null,
                    'lang' => 'en',
                    'content' => 'Thanks for trying the ExecKernel demo.',
                ],
            ],
        ];
    }
}
