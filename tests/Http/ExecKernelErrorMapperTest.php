<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Exception\EdgeReuseException;
use ExecKernel\Exception\EdgeNotAllowedException;
use ExecKernel\Exception\EdgeNotFoundException;
use ExecKernel\Exception\EdgeConditionBlockedException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\ForbiddenEdgePolicyException;
use ExecKernel\Exception\InvalidEdgeException;
use ExecKernel\Exception\InvalidEdgeSelectionException;
use ExecKernel\Exception\NodeNotFoundException;
use ExecKernel\Exception\RuleFailureException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Exception\SessionNotFoundException;
use ExecKernelApi\Http\Middleware\ExecKernelErrorMapper;
use PHPUnit\Framework\TestCase;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpTooManyRequestsException;
use Slim\Psr7\Factory\ServerRequestFactory;

final class ExecKernelErrorMapperTest extends TestCase
{
    private ExecKernelErrorMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ExecKernelErrorMapper();
    }

    public function testMapsInputErrorsToFeInput400(): void
    {
        $mapping = $this->mapper->map(new \InvalidArgumentException('Invalid'));

        self::assertSame('EK-INPUT-400', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Invalid request.', $mapping['message']);
    }

    public function testMapsUnknownHttpRouteToHttp404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');
        $mapping = $this->mapper->map(new HttpNotFoundException($request));

        self::assertSame('EK-HTTP-404', $mapping['code']);
        self::assertSame(404, $mapping['http']);
        self::assertSame('Not Found', $mapping['message']);
    }

    public function testMapsHttpTooManyRequestsToFeRate429(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/rate-limited');
        $mapping = $this->mapper->map(new HttpTooManyRequestsException($request));

        self::assertSame('EK-RATE-429', $mapping['code']);
        self::assertSame(429, $mapping['http']);
    }

    public function testPreservesMissingSessionCode(): void
    {
        $mapping = $this->mapper->map(new SessionNotFoundException('session-id'));

        self::assertSame('EK-SESSION-001', $mapping['code']);
        self::assertSame(404, $mapping['http']);
        self::assertSame('Session not found.', $mapping['message']);
    }

    public function testPreservesSessionExpiredCode(): void
    {
        $mapping = $this->mapper->map(new SessionExpiredException(123, 5, 10));

        self::assertSame('EK-TIME-002', $mapping['code']);
        self::assertSame(410, $mapping['http']);
        self::assertSame('Session expired.', $mapping['message']);
    }

    public function testPreservesNodeSelectionCode(): void
    {
        $mapping = $this->mapper->map(new NodeNotFoundException(12));

        self::assertSame('EK-SELECT-002', $mapping['code']);
        self::assertSame(404, $mapping['http']);
        self::assertSame('Target node does not match.', $mapping['message']);
    }

    public function testPreservesInvalidNavigationCode(): void
    {
        $exception = new InvalidEdgeException(5, 1, 'edge_not_found');
        $mapping = $this->mapper->map($exception);

        self::assertSame('EK-SEC-NAV-001', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge not found.', $mapping['message']);
    }

    public function testPreservesEdgeNotFoundCode(): void
    {
        $mapping = $this->mapper->map(new EdgeNotFoundException(12));

        self::assertSame('EK-SELECT-001', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge not found.', $mapping['message']);
    }

    public function testPreservesEdgeNotAllowedCode(): void
    {
        $mapping = $this->mapper->map(new EdgeNotAllowedException(3, 8));

        self::assertSame('EK-SELECT-001', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge is not allowed from the current node.', $mapping['message']);
    }

    public function testPreservesInvalidEdgeSelectionCode(): void
    {
        $mapping = $this->mapper->map(new InvalidEdgeSelectionException(5, 2));

        self::assertSame('EK-SELECT-001', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Invalid edge selection for the current state.', $mapping['message']);
    }

    public function testMapsCycleErrorsToFeCycle001(): void
    {
        $mapping = $this->mapper->map(new EdgeReuseException(9));

        self::assertSame('EK-CYCLE-001', $mapping['code']);
        self::assertSame(409, $mapping['http']);
        self::assertSame('This edge has already been used in the session.', $mapping['message']);
    }

    public function testPreservesBlockedNavigationCode(): void
    {
        $mapping = $this->mapper->map(new ForbiddenEdgeException(3, 'rule', 'blocked'));

        self::assertSame('EK-SEC-NAV-002', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge blocked by security conditions.', $mapping['message']);
    }

    public function testPreservesRuleFailureCode(): void
    {
        $mapping = $this->mapper->map(new RuleFailureException('rule'));

        self::assertSame('EK-SEC-CON-001', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Invalid or failed rule.', $mapping['message']);
    }

    public function testPreservesEdgeConditionCode(): void
    {
        $mapping = $this->mapper->map(new EdgeConditionBlockedException(10));

        self::assertSame('EK-RULE-003', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge conditions not satisfied.', $mapping['message']);
    }

    public function testPreservesForbiddenPolicyCode(): void
    {
        $mapping = $this->mapper->map(new ForbiddenEdgePolicyException(7));

        self::assertSame('EK-SEC-POL-001', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge forbidden by the security policy.', $mapping['message']);
    }

    public function testCanonicalFunctionalCodesAndSafeMessages(): void
    {
        $cases = [
            [new \ExecKernel\Exception\InvalidContextKeyException(['synthetic-private']), 'EK-SEC-CTX-001', 400],
            [new \ExecKernel\Exception\ContextLimitExceededException(129, 128), 'EK-PERF-003', 400],
            [new \ExecKernel\Exception\UnknownLanguageException('synthetic-private'), 'EK-META-003', 400],
            [new \ExecKernel\Exception\CycleBreakerViolationException(7), 'EK-SEC-CYC-001', 409],
            [new \ExecKernel\Exception\TerminalNodeTransitionException(7), 'EK-STATE-004', 409],
            [new \ExecKernel\Exception\MaxDepthExceededException(3, 4), 'EK-SEC-POL-002', 403],
            [new \ExecKernel\Exception\TransitionRateLimitExceededException(2, 10, 1, 2), 'EK-SEC-POL-003', 429],
            [new \ExecKernel\Exception\SessionStateSizeExceededException(100, 50), 'EK-SEC-POL-004', 403],
            [new \ExecKernel\Exception\HistoryLimitExceededException('edges', 100, 50), 'EK-PERF-004', 409],
            [new \ExecKernel\Exception\SessionIntegrityException('synthetic-private'), 'EK-SEC-SES-001', 409],
            [new \ExecKernel\Exception\SessionPersistenceConflictException('synthetic-private'), 'EK-STATE-007', 409],
        ];
        foreach ($cases as [$exception, $code, $status]) {
            $mapping = $this->mapper->map($exception);
            self::assertSame($exception->ekCode, $mapping['code']);
            self::assertSame($code, $mapping['code']);
            self::assertSame($status, $mapping['http']);
            self::assertSame(['code', 'http', 'message'], array_keys($mapping));
            self::assertStringNotContainsString('synthetic-private', json_encode($mapping, JSON_THROW_ON_ERROR));
        }
    }

    public function testUnknownAndInternalCodesCannotLeakThroughFunctionalMapping(): void
    {
        $exceptions = [
            new \ExecKernel\Exception\GenericExecKernelException('EK-SYNTHETIC-PRIVATE-001', 'synthetic-private'),
            new \ExecKernel\Exception\GenericExecKernelException('EK-API-004', 'synthetic-private'),
            new \ExecKernel\Exception\EdgeConditionBlockedException(1, ekCode: 'EK-SYNTHETIC-PRIVATE-001'),
            new \ExecKernel\Exception\DependencyFailureException(['path' => 'synthetic-private']),
            new \ExecKernel\Exception\InvalidSessionStateException(['reason' => 'synthetic-private']),
            new \ExecKernel\Exception\LoaderInvalidArrayException(['graph_code' => 'synthetic-private', 'payload_graph_code' => 'other']),
        ];
        foreach ($exceptions as $exception) {
            self::assertSame(['code' => 'EK-ENGINE-500', 'http' => 500, 'message' => 'Unexpected error'], $this->mapper->map($exception));
        }
    }

    public function testMethodNotAllowedIsTransportError(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('PATCH', '/execkernel/session/start');
        $mapping = $this->mapper->map(new \Slim\Exception\HttpMethodNotAllowedException($request));
        self::assertSame(['code' => 'EK-HTTP-405', 'http' => 405, 'message' => 'Method Not Allowed'], $mapping);
    }

    public function testMapsUnknownErrorsToFeEngine500(): void
    {
        $mapping = $this->mapper->map(new \RuntimeException('Boom'));

        self::assertSame('EK-ENGINE-500', $mapping['code']);
        self::assertSame(500, $mapping['http']);
        self::assertSame('Unexpected error', $mapping['message']);
    }
}
