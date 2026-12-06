<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Services;

use ExecKernel\Application\GraphInspection;
use ExecKernel\Domain\Engine\EngineResult;
use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Graph\Node;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\ContextValidationPolicy;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernelApi\Application\Ports\ConditionalSessionStoreInterface;
use ExecKernelApi\Application\Ports\StatelessSessionStoreInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Application\Dto\DeleteSessionResponse;
use ExecKernelApi\Application\Dto\NextRequest;
use ExecKernelApi\Application\Dto\ResumeRequest;
use ExecKernelApi\Application\Dto\SessionResponse;
use ExecKernelApi\Application\Dto\StartRequest;
use ExecKernel\Exception\SessionNotFoundException;
use ExecKernelApi\Application\Session\SessionSnapshot;

final class ExecKernelSessionService
{
    private readonly ?\Closure $sessionIdFactory;

    /**
     * @param callable(): string $sessionIdFactory
     */
    public function __construct(
        private readonly ExecKernel $engine,
        private readonly GraphLoaderInterface $loader,
        private readonly SessionStoreInterface $sessionStore,
        ?callable $sessionIdFactory = null,
    ) {
        $this->sessionIdFactory = $sessionIdFactory === null
            ? null
            : \Closure::fromCallable($sessionIdFactory);
    }

    public function start(StartRequest $request): SessionResponse
    {
        $sessionId = $this->generateSessionId();
        $graph = $this->loadRequestedGraph($request->flow);

        $lang = $request->lang ?? $this->resolveLang($graph);
        $context = $this->buildContext($request->context);

        $result = $this->engine->start(
            $graph,
            $lang,
            $context,
            false,
            $sessionId,
            deferEvents: true,
        );

        $this->commit($result, new SessionSnapshot($sessionId, $result->state, $lang));

        return $this->toSessionResponse($sessionId, $result);
    }

    public function next(NextRequest $request): SessionResponse
    {
        $snapshot = $this->loadSnapshot($request->sessionId);

        if ($snapshot === null) {
            throw new SessionNotFoundException($request->sessionId);
        }

        $state = $snapshot->state;
        $graph = $this->loader->load($state->graphCode);
        $lang = $snapshot->lang !== '' ? $snapshot->lang : $this->resolveLang($graph);
        $contextUpdates = $this->buildContext($request->context);

        $result = $this->engine->choose(
            $graph,
            $state,
            $request->edgeId,
            $lang,
            $contextUpdates,
            false,
            $request->sessionId,
            deferEvents: true,
        );

        $this->commit($result, new SessionSnapshot($request->sessionId, $result->state, $lang), $snapshot);

        return $this->toSessionResponse($request->sessionId, $result);
    }

    public function resume(ResumeRequest $request): SessionResponse
    {
        $snapshot = $this->loadSnapshot($request->sessionId);

        if ($snapshot === null) {
            throw new SessionNotFoundException($request->sessionId);
        }

        $state = $snapshot->state;
        $graph = $this->loader->load($state->graphCode);
        $lang = $request->lang ?? $snapshot->lang;
        if ($lang === '') {
            $lang = $this->resolveLang($graph);
        }

        $result = $this->engine->resume(
            $graph,
            $state,
            $lang,
            false,
            $request->sessionId,
        );

        return $this->toSessionResponse($request->sessionId, $result);
    }

    /** @return array{nodes: array, edges: array, labels: array} */
    public function inspect(string|int $flow): array
    {
        return GraphInspection::fromGraph($this->loadRequestedGraph($flow));
    }

    /** @return array<string, mixed> */
    public function status(string $sessionId): array
    {
        $snapshot = $this->loadSnapshot($sessionId);
        if ($snapshot === null) {
            throw new SessionNotFoundException($sessionId);
        }

        $state = $snapshot->state;
        $result = [
            'session_id' => $sessionId,
            'current_node' => $state->currentNodeId,
        ];

        $graph = $this->loader->load($state->graphCode);
        $graph = $this->engine->resolveSessionGraph($graph, $state);
        $node = $graph->nodesById[$state->currentNodeId] ?? null;
        if ($node instanceof Node) {
            $result['node_status'] = $node->isTerminal ? 'terminal' : 'active';
        }

        return $result;
    }

    public function destroy(?string $sessionId): DeleteSessionResponse
    {
        if ($sessionId !== null && $sessionId !== '') {
            $this->sessionStore->delete($sessionId);
            if (!$this->sessionStore instanceof ConditionalSessionStoreInterface
                && !$this->sessionStore instanceof StatelessSessionStoreInterface
                && $this->sessionStore->load($sessionId) !== null) {
                throw new DependencyFailureException(['reason'=>'session_delete_unconfirmed']);
            }
        }

        return new DeleteSessionResponse(true, $sessionId);
    }

    private function commit(EngineResult $result, SessionSnapshot $candidate, ?SessionSnapshot $expected = null): void
    {
        try {
            if ($this->sessionStore instanceof ConditionalSessionStoreInterface) {
                $confirmed = $expected === null
                    ? $this->sessionStore->createIfAbsent($candidate)
                    : $this->sessionStore->saveIfUnchanged($expected, $candidate);
                if ($confirmed->writeVersion === null
                    || ($expected !== null && $confirmed->writeVersion === $expected->writeVersion)
                    || !$confirmed->sameContent($candidate)) {
                    throw new DependencyFailureException(['reason'=>'session_write_unconfirmed']);
                }
            } elseif ($this->sessionStore instanceof StatelessSessionStoreInterface) {
                // An explicitly stateless start is valid, not a persisted session.
                if ($expected !== null) throw new DependencyFailureException(['reason'=>'stateless_update']);
            } else {
                // Compatibility for third-party legacy ports: observable readback,
                // not an atomic CAS guarantee. Never treat a dropped save as success.
                $current = $this->loadSnapshot($candidate->sessionId);
                if ($expected === null ? $current !== null
                    : ($current === null || !$current->sameContent($expected))) {
                    throw new SessionPersistenceConflictException($candidate->sessionId);
                }
                $this->sessionStore->save($candidate);
                $confirmed = $this->loadSnapshot($candidate->sessionId);
                if ($confirmed === null || !$confirmed->sameContent($candidate)) {
                    throw new DependencyFailureException(['reason'=>'session_write_unconfirmed']);
                }
            }
        } catch (\Throwable $error) {
            $result->eventBatch?->discard();
            throw $error;
        }
        $result->eventBatch?->publish();
    }

    private function loadRequestedGraph(string|int $flow): Graph
    {
        $graph = $this->loader->load($flow);
        // A loader is an injected boundary. Check what it actually returned.
        if (is_int($flow) ? $graph->graphId !== $flow
            : ($flow !== $graph->graphCode
                && ($graph->graphId === null || $flow !== (string) $graph->graphId))) {
            throw new FlowNotFoundException((string) $flow);
        }
        return $graph;
    }

    private function loadSnapshot(string $id): ?SessionSnapshot
    {
        $snapshot = $this->sessionStore->load($id);
        if ($snapshot !== null && $snapshot->sessionId !== $id) {
            throw new InvalidSessionStateException(['reason'=>'session_identity_mismatch']);
        }
        return $snapshot;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private function buildContext(?array $payload): Context
    {
        return new Context($payload ?? [], new ContextValidationPolicy(allowArrays: false));
    }

    private function resolveLang(Graph $graph): string
    {
        return $graph->defaultLang ?? '';
    }

    private function toSessionResponse(string $sessionId, EngineResult $result): SessionResponse
    {
        return new SessionResponse(
            $sessionId,
            $result->state->toArray(),
            $result->payload,
        );
    }

    private function generateSessionId(): string
    {
        if ($this->sessionIdFactory !== null) {
            return ($this->sessionIdFactory)();
        }

        return bin2hex(random_bytes(16));
    }
}
