<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernel\Exception\ConditionEvaluationException;
use ExecKernel\Exception\ContextLimitExceededException;
use ExecKernel\Exception\InvalidContextKeyException;
use ExecKernel\Exception\UnknownLanguageException;
use ExecKernel\Exception\DirectCycleException;
use ExecKernel\Exception\EdgeConditionBlockedException;
use ExecKernel\Exception\EdgeNotAllowedException;
use ExecKernel\Exception\EdgeNotFoundException;
use ExecKernel\Exception\EdgeReuseException;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Exception\ForbiddenEdgeException;
use ExecKernel\Exception\ForbiddenEdgePolicyException;
use ExecKernel\Exception\InfiniteLoopRiskException;
use ExecKernel\Exception\InvalidEdgeException;
use ExecKernel\Exception\InvalidEdgeSelectionException;
use ExecKernel\Exception\LoaderInvalidArrayException;
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Exception\NodeNotFoundException;
use ExecKernel\Exception\RaulCycleException;
use ExecKernel\Exception\RuleFailureException;
use ExecKernel\Exception\SessionExpiredException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\Exception\SessionIntegrityException;
use ExecKernel\Exception\SessionNotFoundException as EngineSessionNotFoundException;
use ExecKernelApi\Application\Exceptions\SessionNotFoundException;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpException;
use Slim\Exception\HttpNotFoundException;

final class ExecKernelErrorMapper
{
    /**
     * @return array{code: string, http: int, message: string}
     */
    public function map(\Throwable $exception): array
    {
        $message = $exception->getMessage() !== '' ? $exception->getMessage() : 'Unexpected error';

        if ($exception instanceof EngineSessionNotFoundException
            || $exception instanceof SessionExpiredException
            || $exception instanceof SessionNotFoundException
        ) {
            return ['code' => 'EK-INPUT-400', 'http' => 400, 'message' => 'Session not found.'];
        }

        if ($exception instanceof SessionPersistenceConflictException) {
            return ['code'=>'EK-STATE-007','http'=>409,'message'=>'Conflicto al persistir SessionState.'];
        }
        if ($exception instanceof SessionIntegrityException) {
            return ['code'=>'EK-SEC-SES-001','http'=>409,'message'=>'Fallo de integridad en la sesión.'];
        }
        if ($exception instanceof InvalidContextKeyException) {
            return ['code'=>'EK-INPUT-400','http'=>400,'message'=>'Clave de contexto inválida o prohibida.'];
        }
        if ($exception instanceof ContextLimitExceededException) {
            return ['code'=>'EK-INPUT-400','http'=>400,'message'=>'Context excede el límite permitido.'];
        }
        if ($exception instanceof UnknownLanguageException) {
            return ['code'=>'EK-INPUT-400','http'=>400,'message'=>'Idioma no reconocido.'];
        }
        if ($exception instanceof HttpBadRequestException
            || $exception instanceof \InvalidArgumentException
            || $exception instanceof MalformedRequestException
        ) {
            if (preg_match('//u', $message) !== 1) {
                return ['code'=>'EK-ENGINE-500','http'=>500,'message'=>'Unexpected error'];
            }
            // Only the fixed request-validation messages are public. An
            // arbitrary adapter/engine exception can contain private data.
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
            return ['code'=>'EK-INPUT-400','http'=>400,
                'message'=>in_array($message,$public,true)?$message:'Invalid request.'];
        }

        if ($exception instanceof HttpNotFoundException) {
            return ['code' => 'EK-FLOW-404', 'http' => 404, 'message' => 'Not Found'];
        }

        if ($exception instanceof FlowNotFoundException) {
            return ['code' => 'EK-FLOW-404', 'http' => 404, 'message' => 'Flow no encontrado.'];
        }

        // ArrayGraphLoader distinguishes a graph identifier mismatch via these context keys.
        // Do not turn other malformed graph payloads into a not-found response.
        if ($exception instanceof LoaderInvalidArrayException
            && array_key_exists('graph_code', $exception->context)
            && array_key_exists('payload_graph_code', $exception->context)
        ) {
            return ['code' => 'EK-FLOW-404', 'http' => 404, 'message' => 'Flow no encontrado.'];
        }

        if ($exception instanceof NodeNotFoundException) {
            return ['code' => 'EK-NODE-404', 'http' => 404, 'message' => 'Nodo destino no corresponde.'];
        }

        if ($exception instanceof EdgeNotFoundException
            || $exception instanceof EdgeNotAllowedException
            || $exception instanceof InvalidEdgeException
            || $exception instanceof InvalidEdgeSelectionException
        ) {
            $message = $exception instanceof EdgeNotFoundException ? 'Edge no encontrado.'
                : ($exception instanceof EdgeNotAllowedException ? 'Edge no permitido desde el nodo actual.' : 'Edge inválido para el nodo actual.');
            if ($exception instanceof InvalidEdgeException) {
                $reason = $exception->context['reason'] ?? null;
                if ($reason === 'edge_not_found') {
                    $message = 'Edge no encontrado.';
                }
            }
            if ($exception instanceof InvalidEdgeSelectionException) {
                $message = 'Edge inválido para el nodo actual.';
            }

            return ['code' => 'EK-EDGE-404', 'http' => 400, 'message' => $message];
        }

        if ($exception instanceof EdgeReuseException
            || $exception instanceof RaulCycleException
            || $exception instanceof DirectCycleException
            || $exception instanceof InfiniteLoopRiskException
        ) {
            $message = 'Edge repetido en la sesión.';

            return ['code' => 'EK-CYCLE-001', 'http' => 409, 'message' => $message];
        }

        if ($exception instanceof ForbiddenEdgeException
            || $exception instanceof RuleFailureException
            || $exception instanceof ConditionEvaluationException
            || $exception instanceof ForbiddenEdgePolicyException
            || $exception instanceof EdgeConditionBlockedException
        ) {
            return ['code' => 'EK-RULE-403', 'http' => 403, 'message' => 'Edge bloqueado por condiciones de seguridad.'];
        }

        if ($exception instanceof HttpException) {
            $statusCode = $exception->getCode() ?: $exception->getStatusCode();

            if ($statusCode === 404) {
                return ['code' => 'EK-FLOW-404', 'http' => 404, 'message' => 'Not Found'];
            }

            return [
                'code' => $this->mapErrorCode($statusCode),
                'http' => $statusCode,
                'message' => match ($statusCode) {
                    400 => 'Invalid request.', 403 => 'Forbidden', 405 => 'Method Not Allowed',
                    409 => 'Conflict', 429 => 'Too Many Requests', default => 'Unexpected error',
                },
            ];
        }

        return ['code' => 'EK-ENGINE-500', 'http' => 500, 'message' => 'Unexpected error'];
    }

    private function mapErrorCode(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'EK-INPUT-400',
            403 => 'EK-RULE-403',
            404 => 'EK-FLOW-404',
            409 => 'EK-CYCLE-001',
            429 => 'EK-RATE-429',
            default => 'EK-ENGINE-500',
        };
    }
}
