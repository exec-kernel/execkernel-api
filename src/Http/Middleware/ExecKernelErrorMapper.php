<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernel\Application\Api\Middleware\ErrorHttpMapper;
use ExecKernel\Exception as Domain;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;

final class ExecKernelErrorMapper
{
    /** Known functional errors only. Arbitrary codes, messages and contexts are not public. */
    private const FUNCTIONAL = [
        Domain\SessionNotFoundException::class => ['EK-SESSION-001', 'Session not found.'],
        Domain\SessionExpiredException::class => ['EK-TIME-002', 'Session expired.'],
        Domain\SessionPersistenceConflictException::class => ['EK-STATE-007', 'SessionState persistence conflict.'],
        Domain\SessionIntegrityException::class => ['EK-SEC-SES-001', 'Session integrity check failed.'],
        Domain\InvalidContextKeyException::class => ['EK-SEC-CTX-001', 'Invalid or forbidden context key.'],
        Domain\ContextLimitExceededException::class => ['EK-PERF-003', 'Context exceeds the allowed limit.'],
        Domain\UnknownLanguageException::class => ['EK-META-003', 'Unrecognized language.'],
        Domain\FlowNotFoundException::class => ['EK-API-004', 'Flow not found.'],
        Domain\NodeNotFoundException::class => ['EK-SELECT-002', 'Target node does not match.'],
        Domain\InvalidNodeSelectionException::class => ['EK-SELECT-002', 'Target node does not match.'],
        Domain\EdgeNotFoundException::class => ['EK-SELECT-001', 'Edge not found.'],
        Domain\EdgeNotAllowedException::class => ['EK-SELECT-001', 'Edge is not allowed from the current node.'],
        Domain\InvalidEdgeSelectionException::class => ['EK-SELECT-001', 'Invalid edge selection for the current state.'],
        Domain\EdgeReuseException::class => ['EK-CYCLE-001', 'This edge has already been used in the session.'],
        Domain\CycleBreakerViolationException::class => ['EK-SEC-CYC-001', 'Edge repeated in the session.'],
        Domain\DirectCycleException::class => ['EK-CYCLE-002', 'Direct self-loop detected in the graph.'],
        Domain\InfiniteLoopRiskException::class => ['EK-CYCLE-003', 'Pattern detected that may cause loops.'],
        Domain\ForbiddenEdgeException::class => ['EK-SEC-NAV-002', 'Edge blocked by security conditions.'],
        Domain\ForbiddenEdgePolicyException::class => ['EK-SEC-POL-001', 'Edge forbidden by the security policy.'],
        Domain\EdgeConditionBlockedException::class => ['EK-RULE-003', 'Edge conditions not satisfied.'],
        Domain\ConditionEvaluationException::class => ['EK-RULE-003', 'Condition evaluation failed.'],
        Domain\RuleFailureException::class => ['EK-SEC-CON-001', 'Invalid or failed rule.'],
        Domain\TerminalNodeTransitionException::class => ['EK-STATE-004', 'Cannot continue from a terminal node.'],
        Domain\MaxDepthExceededException::class => ['EK-SEC-POL-002', 'Maximum allowed depth exceeded.'],
        Domain\TransitionRateLimitExceededException::class => ['EK-SEC-POL-003', 'Allowed transition limit exceeded.'],
        Domain\SessionStateSizeExceededException::class => ['EK-SEC-POL-004', 'Session size exceeds the allowed limit.'],
        Domain\HistoryLimitExceededException::class => ['EK-PERF-004', 'History exceeds the allowed limit.'],
        Domain\ConcurrentNavigationException::class => ['EK-RACE-001', 'Concurrent navigation detected.'],
        Domain\SessionLockNotAcquiredException::class => ['EK-LOCK-001', 'Could not acquire the session lock.'],
    ];

    /** @return array{code: string, http: int, message: string} */
    public function map(\Throwable $exception): array
    {
        if ($exception instanceof Domain\InvalidEdgeException) {
            return [
                'code' => $exception->ekCode,
                'http' => 400,
                'message' => ($exception->context['reason'] ?? null) === 'edge_not_found'
                    ? 'Edge not found.' : 'Invalid edge for the current node.',
            ];
        }

        $functional = self::FUNCTIONAL[$exception::class] ?? null;
        if ($exception instanceof Domain\ExecKernelException && $functional !== null
            && $exception->ekCode === $functional[0]) {
            return [
                'code' => $exception->ekCode,
                'http' => (new ErrorHttpMapper())->resolveStatus($exception),
                'message' => $functional[1],
            ];
        }

        if ($exception instanceof HttpBadRequestException
            || $exception instanceof \InvalidArgumentException
            || $exception instanceof Domain\MalformedRequestException
        ) {
            $message = $exception->getMessage();
            if (preg_match('//u', $message) !== 1) {
                return $this->internalError();
            }
            $public = [
                'Invalid JSON payload',
                'flow must be a non-empty string or integer',
                'flow must be a positive integer',
                'lang must be a string when provided',
                'lang must be a non-empty string when provided',
                'session_id must be a non-empty string',
                'edge_id must be an integer',
                'context must be an object',
                'context must be an object with string keys',
                'context must not contain lists',
                'context must not contain nested objects',
                'context contains unsupported value',
            ];
            return [
                'code' => $exception instanceof Domain\MalformedRequestException ? $exception->ekCode : 'EK-INPUT-400',
                'http' => 400,
                'message' => in_array($message, $public, true) ? $message : 'Invalid request.',
            ];
        }

        if ($exception instanceof HttpException) {
            $status = $exception->getCode();
            if ($status < 400 || $status > 599) {
                return $this->internalError();
            }
            return [
                'code' => match ($status) {
                    400 => 'EK-INPUT-400',
                    401 => 'EK-API-003',
                    429 => 'EK-RATE-429',
                    default => $status >= 500 ? 'EK-ENGINE-500' : 'EK-HTTP-' . $status,
                },
                'http' => $status,
                'message' => match ($status) {
                    400 => 'Invalid request.', 401 => 'Unauthorized.', 403 => 'Forbidden',
                    404 => 'Not Found', 405 => 'Method Not Allowed', 409 => 'Conflict',
                    429 => 'Too Many Requests', default => 'Unexpected error',
                },
            ];
        }

        return $this->internalError();
    }

    /** @return array{code: string, http: int, message: string} */
    private function internalError(): array
    {
        return ['code' => 'EK-ENGINE-500', 'http' => 500, 'message' => 'Unexpected error'];
    }
}
