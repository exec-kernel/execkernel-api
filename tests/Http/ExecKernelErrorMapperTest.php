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

    public function testMapsHttpNotFoundToFeFlow404(): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');
        $mapping = $this->mapper->map(new HttpNotFoundException($request));

        self::assertSame('EK-FLOW-404', $mapping['code']);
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

    public function testMapsEngineSessionNotFoundToFeInput400(): void
    {
        $mapping = $this->mapper->map(new SessionNotFoundException('session-id'));

        self::assertSame('EK-INPUT-400', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Session not found.', $mapping['message']);
    }

    public function testMapsSessionExpiredToFeInput400(): void
    {
        $mapping = $this->mapper->map(new SessionExpiredException(123, 5, 10));

        self::assertSame('EK-INPUT-400', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Session not found.', $mapping['message']);
    }

    public function testMapsNodeNotFoundToFeNode404(): void
    {
        $mapping = $this->mapper->map(new NodeNotFoundException(12));

        self::assertSame('EK-NODE-404', $mapping['code']);
        self::assertSame(404, $mapping['http']);
        self::assertSame('Nodo destino no corresponde.', $mapping['message']);
    }

    public function testMapsInvalidEdgeToFeEdge404(): void
    {
        $exception = new InvalidEdgeException(5, 1, 'edge_not_found');
        $mapping = $this->mapper->map($exception);

        self::assertSame('EK-EDGE-404', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge no encontrado.', $mapping['message']);
    }

    public function testMapsEdgeNotFoundToFeEdge404(): void
    {
        $mapping = $this->mapper->map(new EdgeNotFoundException(12));

        self::assertSame('EK-EDGE-404', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge no encontrado.', $mapping['message']);
    }

    public function testMapsEdgeNotAllowedToFeEdge404(): void
    {
        $mapping = $this->mapper->map(new EdgeNotAllowedException(3, 8));

        self::assertSame('EK-EDGE-404', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge no permitido desde el nodo actual.', $mapping['message']);
    }

    public function testMapsInvalidEdgeSelectionToFeEdge404(): void
    {
        $mapping = $this->mapper->map(new InvalidEdgeSelectionException(5, 2));

        self::assertSame('EK-EDGE-404', $mapping['code']);
        self::assertSame(400, $mapping['http']);
        self::assertSame('Edge inválido para el nodo actual.', $mapping['message']);
    }

    public function testMapsCycleErrorsToFeCycle001(): void
    {
        $mapping = $this->mapper->map(new EdgeReuseException(9));

        self::assertSame('EK-CYCLE-001', $mapping['code']);
        self::assertSame(409, $mapping['http']);
        self::assertSame('Edge repetido en la sesión.', $mapping['message']);
    }

    public function testMapsRuleErrorsToFeRule403(): void
    {
        $mapping = $this->mapper->map(new ForbiddenEdgeException(3, 'rule', 'blocked'));

        self::assertSame('EK-RULE-403', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge bloqueado por condiciones de seguridad.', $mapping['message']);
    }

    public function testMapsRuleFailureToFeRule403(): void
    {
        $mapping = $this->mapper->map(new RuleFailureException('rule'));

        self::assertSame('EK-RULE-403', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge bloqueado por condiciones de seguridad.', $mapping['message']);
    }

    public function testMapsEdgeConditionBlockedToFeRule403(): void
    {
        $mapping = $this->mapper->map(new EdgeConditionBlockedException(10));

        self::assertSame('EK-RULE-403', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge bloqueado por condiciones de seguridad.', $mapping['message']);
    }

    public function testMapsForbiddenEdgePolicyToFeRule403(): void
    {
        $mapping = $this->mapper->map(new ForbiddenEdgePolicyException(7));

        self::assertSame('EK-RULE-403', $mapping['code']);
        self::assertSame(403, $mapping['http']);
        self::assertSame('Edge bloqueado por condiciones de seguridad.', $mapping['message']);
    }

    public function testMapsUnknownErrorsToFeEngine500(): void
    {
        $mapping = $this->mapper->map(new \RuntimeException('Boom'));

        self::assertSame('EK-ENGINE-500', $mapping['code']);
        self::assertSame(500, $mapping['http']);
        self::assertSame('Unexpected error', $mapping['message']);
    }
}
