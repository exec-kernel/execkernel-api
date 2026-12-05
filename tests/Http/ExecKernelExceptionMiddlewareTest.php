<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Exception\EdgeNotFoundException;
use ExecKernel\Exception\EdgeReuseException;
use ExecKernel\Exception\EdgeConditionBlockedException;
use ExecKernel\Exception\EdgeNotAllowedException;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\ForbiddenEdgePolicyException;
use ExecKernel\Exception\InfiniteLoopRiskException;
use ExecKernel\Exception\InvalidEdgeSelectionException;
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Exception\NodeNotFoundException;
use ExecKernel\Exception\RuleFailureException;
use ExecKernelApi\Application\Exceptions\SessionNotFoundException;
use ExecKernelApi\Http\Middleware\ExecKernelErrorMapper;
use ExecKernelApi\Http\Middleware\ExecKernelExceptionMiddleware;
use ExecKernelApi\Http\Middleware\TraceIdMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpTooManyRequestsException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class ExecKernelExceptionMiddlewareTest extends TestCase
{
    /**
     * @return array{0: ResponseInterface, 1: array<string, mixed>}
     */
    private function handleException(\Throwable $exception, ?ExecKernelErrorMapper $errorMapper = null): array
    {
        $middleware = new ExecKernelExceptionMiddleware(
            new ResponseFactory(),
            $errorMapper,
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withAttribute('trace_id', 'trace-test');
        $handler = new class($exception) implements RequestHandlerInterface {
            public function __construct(private readonly \Throwable $exception)
            {
            }

            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return [$response, $payload];
    }

    public function testMapsInputErrorsToFeInput400(): void
    {
        [$response, $payload] = $this->handleException(new \InvalidArgumentException('Invalid'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
        self::assertSame('trace-test', $payload['error']['details']['trace_id']);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testMapsMalformedRequestToFeInput400(): void
    {
        [$response, $payload] = $this->handleException(new MalformedRequestException('Bad payload'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
    }

    public function testMapsSessionNotFoundToFeInput400(): void
    {
        [$response, $payload] = $this->handleException(new SessionNotFoundException());

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-INPUT-400', $payload['error']['code']);
    }

    public function testMapsFlowNotFoundToFeFlow404(): void
    {
        [$response, $payload] = $this->handleException(new FlowNotFoundException('missing-flow'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-FLOW-404', $payload['error']['code']);
    }

    public function testMapsHttpTooManyRequestsToFeRate429(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/rate-limited');
        $exception = new HttpTooManyRequestsException($request);

        [$response, $payload] = $this->handleException($exception);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('EK-RATE-429', $payload['error']['code']);
    }

    public function testMapsNodeNotFoundToFeNode404(): void
    {
        [$response, $payload] = $this->handleException(new NodeNotFoundException(12));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('EK-NODE-404', $payload['error']['code']);
    }

    public function testMapsEdgeErrorsToFeEdge404(): void
    {
        [$response, $payload] = $this->handleException(new EdgeNotFoundException(5));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('EK-EDGE-404', $payload['error']['code']);
    }

    public function testMapsEdgeSelectionErrorsToFeEdge404(): void
    {
        [$selectionResponse, $selectionPayload] = $this->handleException(new InvalidEdgeSelectionException(3, 7));

        self::assertSame(400, $selectionResponse->getStatusCode());
        self::assertSame('EK-EDGE-404', $selectionPayload['error']['code']);

        [$notAllowedResponse, $notAllowedPayload] = $this->handleException(new EdgeNotAllowedException(8, 2));

        self::assertSame(400, $notAllowedResponse->getStatusCode());
        self::assertSame('EK-EDGE-404', $notAllowedPayload['error']['code']);
    }

    public function testMapsCycleErrorsToFeCycle001(): void
    {
        [$response, $payload] = $this->handleException(new EdgeReuseException(9));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('EK-CYCLE-001', $payload['error']['code']);
    }

    public function testMapsInfiniteLoopRiskToFeCycle001(): void
    {
        [$response, $payload] = $this->handleException(new InfiniteLoopRiskException());

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('EK-CYCLE-001', $payload['error']['code']);
    }

    public function testMapsRuleErrorsToFeRule403(): void
    {
        [$response, $payload] = $this->handleException(new ForbiddenEdgeException(3, 'rule', 'blocked'));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('EK-RULE-403', $payload['error']['code']);
    }

    public function testMapsRuleFailureExceptionsToFeRule403(): void
    {
        [$conditionResponse, $conditionPayload] = $this->handleException(new EdgeConditionBlockedException(3));

        self::assertSame(403, $conditionResponse->getStatusCode());
        self::assertSame('EK-RULE-403', $conditionPayload['error']['code']);

        [$policyResponse, $policyPayload] = $this->handleException(new ForbiddenEdgePolicyException(4));

        self::assertSame(403, $policyResponse->getStatusCode());
        self::assertSame('EK-RULE-403', $policyPayload['error']['code']);

        [$ruleResponse, $rulePayload] = $this->handleException(new RuleFailureException('rule'));

        self::assertSame(403, $ruleResponse->getStatusCode());
        self::assertSame('EK-RULE-403', $rulePayload['error']['code']);
    }

    public function testMapsJsonEncodeErrorsToFeEngine500(): void
    {
        $invalidPayload = "\xB1\x31";
        try {
            json_encode(['payload' => $invalidPayload], JSON_THROW_ON_ERROR);
            $this->fail('Expected JsonException was not thrown.');
        } catch (\JsonException $exception) {
            [$response, $payload] = $this->handleException($exception);

            self::assertSame(500, $response->getStatusCode());
            self::assertSame('EK-ENGINE-500', $payload['error']['code']);
        }
    }

    public function testFallsBackToMinimalPayloadWhenJsonEncodingFails(): void
    {
        $invalidMessage = "\xB1\x31";

        [$response, $payload] = $this->handleException(new \InvalidArgumentException($invalidMessage));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('EK-ENGINE-500', $payload['error']['code']);
        self::assertSame('Unexpected error', $payload['error']['message']);
        self::assertSame(500, $payload['error']['details']['http']);
        self::assertSame('trace-test', $payload['error']['details']['trace_id']);
        self::assertSame('trace-test', $response->getHeaderLine('X-Trace-Id'));
    }

    public function testMapsUnknownErrorsToFeEngine500(): void
    {
        [$response, $payload] = $this->handleException(new \RuntimeException('Boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('EK-ENGINE-500', $payload['error']['code']);
    }

    public function testExceptionMiddlewareWrapsTraceIdWhenMiddlewareThrows(): void
    {
        $app = AppFactory::create();
        $app->add(new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                throw new \RuntimeException('Boom from middleware');
            }
        });
        $app->add(new TraceIdMiddleware(static fn (): string => 'trace-test'));
        $app->add(new ExecKernelExceptionMiddleware($app->getResponseFactory()));

        $app->get('/', static function (): ResponseInterface {
            return new Response();
        });

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');
        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('EK-ENGINE-500', $payload['error']['code']);
        $traceId = $payload['error']['details']['trace_id'] ?? null;

        self::assertIsString($traceId);
        self::assertNotSame('', $traceId);
        self::assertSame($traceId, $response->getHeaderLine('X-Trace-Id'));
    }

    public function testExceptionMiddlewareUsesIncomingTraceIdHeader(): void
    {
        $middleware = new ExecKernelExceptionMiddleware(
            new ResponseFactory(),
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/')
            ->withHeader('X-Trace-Id', 'incoming-trace');
        $handler = new class implements RequestHandlerInterface {
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('Boom');
            }
        };

        $response = $middleware->process($request, $handler);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('incoming-trace', $payload['error']['details']['trace_id']);
        self::assertSame('incoming-trace', $response->getHeaderLine('X-Trace-Id'));
    }
}
