<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Application\Services;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Application\Dto\NextRequest;
use ExecKernelApi\Application\Dto\ResumeRequest;
use ExecKernelApi\Application\Dto\StartRequest;
use ExecKernelApi\Application\Exceptions\SessionNotFoundException;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use PHPUnit\Framework\TestCase;

final class ExecKernelSessionServiceTest extends TestCase
{
    public function testStartOrchestratesEngineAndPersistsState(): void
    {
        $graph = $this->demoGraph();
        $engine = (new ExecKernelFactory())->build();
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);
        $persisted = null;
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });

        $loader->expects($this->once())
            ->method('load')
            ->with($graph->graphCode)
            ->willReturn($graph);

        $store->expects($this->once())
            ->method('save')
            ->with(
                $this->callback(function (SessionSnapshot $snapshot) use ($graph): bool {
                    return $snapshot->sessionId === 'session-1'
                        && $snapshot->state->flowId === $graph->graphId
                        && $snapshot->lang === 'es';
                }),
            )->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });

        $service = new ExecKernelSessionService(
            $engine,
            $loader,
            $store,
            fn (): string => 'session-1',
        );

        $response = $service->start(new StartRequest($graph->graphCode, 'es', ['foo' => 'bar']));

        $this->assertSame('session-1', $response->sessionId);
        $this->assertSame($graph->graphId, $response->state['flow_id']);
        $this->assertSame('node', $response->payload['type']);
    }

    public function testNextOrchestratesEngineAndPersistsState(): void
    {
        $graph = $this->demoGraph();
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'es', new Context([]), false, 'session-1');
        $state = $startResult->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $persisted = new SessionSnapshot('session-1', $state, 'es');
        $store->expects($this->exactly(3))->method('load')->with('session-1')
            ->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->once())
            ->method('save')
            ->with(
                $this->callback(function (SessionSnapshot $snapshot): bool {
                    return $snapshot->sessionId === 'session-1'
                        && $snapshot->state->currentNodeId === 2
                        && $snapshot->lang === 'es';
                }),
            )->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->next(new NextRequest('session-1', 10, ['key' => 'value']));

        $this->assertSame('session-1', $response->sessionId);
        $this->assertSame(2, $response->state['current_node']);
        $this->assertSame('terminal', $response->payload['type']);
    }

    public function testStartRejectsContextContainingLists(): void
    {
        $graph = $this->demoGraph();
        $engine = (new ExecKernelFactory())->build();
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $loader->expects($this->once())
            ->method('load')
            ->with($graph->graphCode)
            ->willReturn($graph);

        $store->expects($this->never())
            ->method('save');

        $service = new ExecKernelSessionService(
            $engine,
            $loader,
            $store,
            fn (): string => 'session-1',
        );

        $this->expectException(InvalidSessionStateException::class);

        $service->start(new StartRequest($graph->graphCode, 'es', ['items' => ['a']]));
    }

    public function testNextRejectsContextContainingLists(): void
    {
        $graph = $this->demoGraph();
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'es', new Context([]), false, 'session-1');
        $state = $startResult->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('load')
            ->with('session-1')
            ->willReturn(new SessionSnapshot('session-1', $state, 'es'));

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->never())
            ->method('save');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $this->expectException(InvalidSessionStateException::class);

        $service->next(new NextRequest('session-1', 10, ['items' => ['a']]));
    }

    public function testStartPersistsDefaultLangWhenMissing(): void
    {
        $graph = $this->makeGraphWithLangs('en');
        $engine = (new ExecKernelFactory())->build();
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);
        $persisted = null;
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });

        $loader->expects($this->once())
            ->method('load')
            ->with('flow-lang')
            ->willReturn($graph);

        $store->expects($this->once())
            ->method('save')
            ->with(
                $this->callback(function (SessionSnapshot $snapshot) use ($graph): bool {
                    return $snapshot->sessionId === 'session-lang'
                        && $snapshot->state->flowId === $graph->graphId
                        && $snapshot->lang === $graph->defaultLang;
                }),
            )->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });

        $service = new ExecKernelSessionService(
            $engine,
            $loader,
            $store,
            fn (): string => 'session-lang',
        );

        $response = $service->start(new StartRequest('flow-lang', null, []));

        $this->assertSame('session-lang', $response->sessionId);
        $this->assertSame('node', $response->payload['type']);
    }

    public function testNextReusesPersistedLangWhenRequestDoesNotProvideLang(): void
    {
        $graph = $this->makeGraphWithLangs('en');
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'en', new Context([]), false, 'session-lang');
        $state = $startResult->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $persisted = new SessionSnapshot('session-lang', $state, 'es');
        $store->expects($this->exactly(3))->method('load')->with('session-lang')
            ->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->once())
            ->method('save')
            ->with(
                $this->callback(function (SessionSnapshot $snapshot): bool {
                    return $snapshot->sessionId === 'session-lang'
                        && $snapshot->lang === 'es'
                        && $snapshot->state->currentNodeId === 2;
                }),
            )->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->next(new NextRequest('session-lang', 10, []));

        $this->assertSame('terminal', $response->payload['type']);
        $this->assertSame('es', $response->payload['outputs'][0]['lang']);
    }

    public function testResumeReusesPersistedLangWhenRequestDoesNotProvideLang(): void
    {
        $graph = $this->makeGraphWithLangs('en');
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'en', new Context([]), false, 'session-lang');
        $state = $engine
            ->choose($graph, $startResult->state, 10, 'en', new Context([]), false, 'session-lang')
            ->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('load')
            ->with('session-lang')
            ->willReturn(new SessionSnapshot('session-lang', $state, 'es'));

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->never())
            ->method('save');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->resume(new ResumeRequest('session-lang', null));

        $this->assertSame('terminal', $response->payload['type']);
        $this->assertSame('es', $response->payload['outputs'][0]['lang']);
    }

    public function testNextFallsBackToDefaultLangWhenSnapshotLangEmpty(): void
    {
        $graph = $this->makeGraphWithLangs('en');
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'es', new Context([]), false, 'session-lang');
        $state = $startResult->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $persisted = new SessionSnapshot('session-lang', $state, '');
        $store->expects($this->exactly(3))->method('load')->with('session-lang')
            ->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->once())
            ->method('save')
            ->with(
                $this->callback(function (SessionSnapshot $snapshot) use ($graph): bool {
                    return $snapshot->sessionId === 'session-lang'
                        && $snapshot->lang === $graph->defaultLang;
                }),
            )->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->next(new NextRequest('session-lang', 10, []));

        $this->assertSame('terminal', $response->payload['type']);
        $this->assertSame('en', $response->payload['outputs'][0]['lang']);
    }

    public function testResumeFallsBackToDefaultLangWhenSnapshotLangEmpty(): void
    {
        $graph = $this->makeGraphWithLangs('en');
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'es', new Context([]), false, 'session-lang');
        $state = $engine
            ->choose($graph, $startResult->state, 10, 'es', new Context([]), false, 'session-lang')
            ->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('load')
            ->with('session-lang')
            ->willReturn(new SessionSnapshot('session-lang', $state, ''));

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->never())
            ->method('save');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->resume(new ResumeRequest('session-lang', null));

        $this->assertSame('terminal', $response->payload['type']);
        $this->assertSame('en', $response->payload['outputs'][0]['lang']);
    }

    public function testNextThrowsSessionNotFoundWhenMissing(): void
    {
        $engine = (new ExecKernelFactory())->build();
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('load')
            ->with('session-missing')
            ->willReturn(null);

        $loader->expects($this->never())
            ->method('load');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $this->expectException(SessionNotFoundException::class);

        $service->next(new NextRequest('session-missing', 10, ['key' => 'value']));
    }

    public function testResumeOrchestratesEngineWithoutPersisting(): void
    {
        $graph = $this->demoGraph();
        $engine = (new ExecKernelFactory())->build();
        $startResult = $engine->start($graph, 'es', new Context([]), false, 'session-1');
        $state = $startResult->state;
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('load')
            ->with('session-1')
            ->willReturn(new SessionSnapshot('session-1', $state, 'es'));

        $loader->expects($this->once())
            ->method('load')
            ->with($state->graphCode)
            ->willReturn($graph);

        $store->expects($this->never())
            ->method('save');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->resume(new ResumeRequest('session-1', 'es'));

        $this->assertSame('session-1', $response->sessionId);
        $this->assertSame($state->currentNodeId, $response->state['current_node']);
        $this->assertSame('node', $response->payload['type']);
    }

    public function testDestroyDeletesSessionWhenProvided(): void
    {
        $engine = (new ExecKernelFactory())->build();
        $loader = $this->createMock(GraphLoaderInterface::class);
        $store = $this->createMock(SessionStoreInterface::class);

        $store->expects($this->once())
            ->method('delete')
            ->with('session-1');

        $service = new ExecKernelSessionService($engine, $loader, $store);

        $response = $service->destroy('session-1');

        $this->assertTrue($response->deleted);
        $this->assertSame('session-1', $response->sessionId);
    }

    private function demoGraph(): Graph
    {
        $config = require dirname(__DIR__, 3) . '/resources/graphs/demo.php';
        $payload = $config['graph'] ?? [];

        $loader = new ArrayGraphLoader($payload);

        return $loader->load($payload['graph_code'] ?? 'demo-flow');
    }

    private function makeState(int $flowId, int $nodeId): SessionState
    {
        return new SessionState(
            'demo-flow',
            $nodeId,
            new Context([]),
            new History([], [$nodeId]),
            123,
            123,
            123,
            null,
            null,
            flowId: $flowId,
        );
    }

    private function makeGraphWithLangs(string $defaultLang): Graph
    {
        $payload = [
            'graph_code' => 'flow-lang',
            'graph_id' => 2001,
            'default_lang' => $defaultLang,
            'allowed_langs' => ['en', 'es'],
            'root_node_id' => 1,
            'nodes' => [
                ['id' => 1, 'is_terminal' => false],
                ['id' => 2, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 10, 'from' => 1, 'to' => 2],
            ],
            'labels' => [
                ['edge_id' => 10, 'lang' => 'en', 'text' => 'Continue'],
                ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar'],
            ],
            'metadata' => [
                ['id' => 101, 'node_id' => 1, 'lang' => 'en', 'title' => 'Welcome'],
                ['id' => 102, 'node_id' => 1, 'lang' => 'es', 'title' => 'Bienvenido'],
                ['id' => 201, 'node_id' => 2, 'lang' => 'en', 'title' => 'Finish'],
                ['id' => 202, 'node_id' => 2, 'lang' => 'es', 'title' => 'Fin'],
            ],
            'outputs' => [
                ['node_id' => 2, 'type' => 'content', 'label' => 'Final', 'content' => 'Done', 'lang' => 'en'],
                ['node_id' => 2, 'type' => 'content', 'label' => 'Final', 'content' => 'Hecho', 'lang' => 'es'],
            ],
            'conditions' => [],
        ];

        $loader = new ArrayGraphLoader($payload);

        return $loader->load('flow-lang');
    }

    public function testStartUsesDeclaredRootWithIncomingEdges(): void
    {
        $graph = (new ArrayGraphLoader([
            'graph_code' => 'root-audit',
            'graph_id' => 2002,
            'root_node_id' => 20,
            'nodes' => [
                ['id' => 10, 'is_terminal' => false],
                ['id' => 20, 'is_terminal' => false],
                ['id' => 30, 'is_terminal' => true],
            ],
            'edges' => [
                ['id' => 1, 'from' => 20, 'to' => 10],
                ['id' => 2, 'from' => 10, 'to' => 20],
                ['id' => 3, 'from' => 20, 'to' => 30],
            ],
            'outputs' => [['node_id' => 30, 'type' => 'content', 'label' => 'Done', 'content' => 'Done']],
        ]))->load('root-audit');
        $loader = $this->createMock(GraphLoaderInterface::class);
        $loader->expects($this->once())->method('load')->with('root-audit')->willReturn($graph);
        $store = $this->createMock(SessionStoreInterface::class);
        $persisted = null;
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(static function () use (&$persisted): ?SessionSnapshot { return $persisted; });
        $store->expects($this->once())->method('save')->with($this->callback(
            fn (SessionSnapshot $snapshot): bool => $snapshot->state->currentNodeId === 20
                && $snapshot->state->history->nodes() === [20]
        ))->willReturnCallback(static function (SessionSnapshot $snapshot) use (&$persisted): void { $persisted = $snapshot; });
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(), $loader, $store, fn (): string => 'root-test');
        $result = $service->start(new StartRequest('root-audit', 'es', []));
        self::assertSame('root-test', $result->sessionId);
        self::assertSame(20, $result->state['current_node']);
    }

    public function testTerminalWithoutOutputsFinishesThroughServiceAndRestores(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code' => 'empty-output',
            'graph_id' => 2003,
            'root_node_id' => 1,
            'nodes' => [['id'=>1,'is_terminal'=>false], ['id'=>2,'is_terminal'=>true]],
            'edges' => [['id'=>10,'from'=>1,'to'=>2]],
        ]);
        $store = new \ExecKernelApi\Infrastructure\Session\InMemorySessionStore();
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(), $loader, $store, fn (): string => 'empty-output-test');
        $start = $service->start(new StartRequest('empty-output', 'es', []));
        $end = $service->next(new NextRequest($start->sessionId, 10, []));
        self::assertSame(2, $end->state['current_node']);
        self::assertSame('terminal', $end->payload['type']);
        self::assertSame([], $end->payload['outputs']);
        self::assertSame([1,2], $store->load($start->sessionId)->state->history->nodes());
        $resumed = $service->resume(new ResumeRequest($start->sessionId, 'es'));
        self::assertSame('terminal', $resumed->payload['type']);
        self::assertSame([], $resumed->payload['outputs']);
    }

    public function testUnlabeledRedirectSurvivesApiSessionAndResume(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code' => 'unlabeled-output',
            'graph_id' => 2004,
            'root_node_id' => 1,
            'nodes' => [['id'=>1,'is_terminal'=>false], ['id'=>2,'is_terminal'=>true]],
            'edges' => [['id'=>407,'from'=>1,'to'=>2]],
            'outputs' => [['node_id'=>2,'type'=>'redirect','url'=>'https://example.test/out']],
        ]);
        $store = new \ExecKernelApi\Infrastructure\Session\InMemorySessionStore();
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(), $loader, $store, fn (): string => 'unlabeled-test');
        $start = $service->start(new StartRequest('unlabeled-output', 'es', []));
        $end = $service->next(new NextRequest($start->sessionId, 407, []));
        self::assertSame('terminal', $end->payload['type']);
        self::assertSame('redirect', $end->payload['outputs'][0]['type']);
        self::assertSame('https://example.test/out', $end->payload['outputs'][0]['url']);
        self::assertNull($end->payload['outputs'][0]['label']);
        $restored = $service->resume(new ResumeRequest($start->sessionId, 'es'));
        self::assertSame($end->payload['outputs'], $restored->payload['outputs']);
    }

    public function testCodeOnlyGraphSurvivesRealSqlitePersistenceAndResume(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'code-only','root_node_id'=>20,
            'nodes'=>[['id'=>20,'is_terminal'=>false],['id'=>90,'is_terminal'=>true]],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
        ]);
        $pdo = new \PDO('sqlite::memory:', options:[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
        $schema = (file_get_contents(dirname(__DIR__,3).'/database/migrations/001_create_execkernel_sessions.sql') . file_get_contents(dirname(__DIR__,3).'/database/migrations/002_session_conditional_persistence.sql'));
        $pdo->exec($schema);
        $store = new \ExecKernelApi\Infrastructure\Session\PdoSessionStore($pdo);
        $engine = (new ExecKernelFactory())->build();
        $service = new ExecKernelSessionService($engine,$loader,$store,fn()=> 'code-only-session');
        $start = $service->start(new StartRequest('code-only','es',[]));
        self::assertSame('code-only',$start->state['graph_code']);
        self::assertNull($start->state['flow_id']);
        self::assertSame('code-only',$store->load($start->sessionId)->state->graphCode);
        self::assertNull($store->load($start->sessionId)->state->flowId);
        $service = new ExecKernelSessionService($engine,$loader,new \ExecKernelApi\Infrastructure\Session\PdoSessionStore($pdo));
        $end = $service->next(new NextRequest($start->sessionId,407,[]));
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame('code-only',$end->state['graph_code']);
        $restored = $service->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertSame($end->state,$restored->state);
        self::assertSame('terminal',$service->status($start->sessionId)['node_status']);
    }

    public function testAvailabilitySurvivesApiNavigationAndBlockedChoiceDoesNotPersist(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'availability-api','root_node_id'=>20,
            'nodes'=>[
                ['id'=>20,'is_terminal'=>false],['id'=>10,'is_terminal'=>false],
                ['id'=>90,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>101,'from'=>20,'to'=>10],['id'=>102,'from'=>10,'to'=>20],
                ['id'=>407,'from'=>20,'to'=>90],
            ],
            'conditions'=>[
                ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
            ],
        ]);
        $store = new \ExecKernelApi\Infrastructure\Session\InMemorySessionStore();
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(),$loader,$store,fn()=> 'availability-session');
        $start = $service->start(new StartRequest('availability-api','es',['age'=>16]));
        $edges = array_column($start->payload['edges'],null,'id');
        self::assertSame('available',$edges[101]['availability']);
        self::assertFalse($edges[407]['enabled']);
        self::assertSame('blocked',$edges[407]['availability']);
        self::assertSame('context_value_failed',$edges[407]['disabled_reason']);
        $before = $store->load($start->sessionId)->state->toArray();
        try {
            $service->next(new NextRequest($start->sessionId,407,[]));
            self::fail('Blocked edge accepted.');
        } catch (\ExecKernel\Exception\ExecKernelException $exception) {
            self::assertSame('EK-SEC-NAV-002',$exception->ekCode);
        }
        self::assertSame($before,$store->load($start->sessionId)->state->toArray());
        $service->next(new NextRequest($start->sessionId,101,[]));
        $back = $service->next(new NextRequest($start->sessionId,102,[]));
        $edges = array_column($back->payload['edges'],null,'id');
        self::assertSame('node',$back->payload['type']);
        self::assertFalse($edges[101]['enabled']);
        self::assertSame('cycle_blocked',$edges[101]['disabled_reason']);
        self::assertSame('context_value_failed',$edges[407]['disabled_reason']);
        $restored = $service->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertSame($back->payload,$restored->payload);
        self::assertSame([101,102],$restored->state['history']['edges']);
    }

    public function testContextUpdatesParticipateInChoiceBeforeSessionPersistence(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'candidate-api','root_node_id'=>20,
            'nodes'=>[['id'=>20,'is_terminal'=>false],['id'=>90,'is_terminal'=>true]],
            'edges'=>[['id'=>407,'from'=>20,'to'=>90]],
            'conditions'=>[
                ['edge_id'=>407,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]],
            ],
        ]);
        $store = new \ExecKernelApi\Infrastructure\Session\InMemorySessionStore();
        $counter = 0;
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(),$loader,$store,
            function () use (&$counter): string { return 'candidate-session-'.++$counter; });
        $young = $service->start(new StartRequest('candidate-api','es',['age'=>16,'channel'=>'web']));
        self::assertFalse($young->payload['edges'][0]['enabled']);
        $end = $service->next(new NextRequest($young->sessionId,407,['age'=>20]));
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame(['age'=>20,'channel'=>'web'],$end->state['context']);
        self::assertSame([407],$end->state['history']['edges']);
        self::assertSame($end->state,$service->resume(new ResumeRequest($young->sessionId,'es'))->state);

        $adult = $service->start(new StartRequest('candidate-api','es',['age'=>20]));
        self::assertTrue($adult->payload['edges'][0]['enabled']);
        $before = $store->load($adult->sessionId)->state->toArray();
        try {
            $service->next(new NextRequest($adult->sessionId,407,['age'=>16]));
            self::fail('The updated context should block the transition.');
        } catch (\ExecKernel\Exception\ExecKernelException $exception) {
            self::assertSame('EK-SEC-NAV-002',$exception->ekCode);
        }
        self::assertSame($before,$store->load($adult->sessionId)->state->toArray());
        self::assertSame(20,$service->resume(new ResumeRequest($adult->sessionId,'es'))->state['context']['age']);
    }

    public function testSignedIdsAndNeutralOutputsSurviveApiSession(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'signed-api','root_node_id'=>-7,
            'default_lang'=>'es','allowed_langs'=>['es','en'],
            'nodes'=>[
                ['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>false],
                ['id'=>-9,'is_terminal'=>true],
            ],
            'edges'=>[
                ['id'=>0,'from'=>-7,'to'=>0],['id'=>-42,'from'=>0,'to'=>-9],
            ],
            'outputs'=>[
                ['node_id'=>-9,'type'=>'redirect','url'=>'https://example.test/shared'],
                ['node_id'=>-9,'type'=>'content','content'=>'Fin','lang'=>'es'],
                ['node_id'=>-9,'type'=>'content','content'=>'End','lang'=>'en'],
                ['node_id'=>-9,'type'=>'content','content'=>'Shared'],
            ],
        ]);
        $pdo = new \PDO('sqlite::memory:',options:[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((file_get_contents(dirname(__DIR__,3).'/database/migrations/001_create_execkernel_sessions.sql') . file_get_contents(dirname(__DIR__,3).'/database/migrations/002_session_conditional_persistence.sql')));
        $store = new \ExecKernelApi\Infrastructure\Session\PdoSessionStore($pdo);
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(),$loader,$store,fn()=> 'signed-session');
        $start = $service->start(new StartRequest('signed-api','en',[]));
        self::assertSame(-7,$start->state['current_node']);
        self::assertSame(0,$start->payload['edges'][0]['id']);
        $zero = $service->next(NextRequest::fromArray(['session_id'=>$start->sessionId,'edge_id'=>0]));
        self::assertSame(0,$zero->state['current_node']);
        self::assertSame(0,$service->status($start->sessionId)['current_node']);
        $end = $service->next(NextRequest::fromArray(['session_id'=>$start->sessionId,'edge_id'=>-42]));
        self::assertSame(-9,$end->state['current_node']);
        self::assertSame([0,-42],$end->state['history']['edges']);
        self::assertSame([null,'en',null],array_column($end->payload['outputs'],'lang'));
        self::assertSame([null,'End','Shared'],array_column($end->payload['outputs'],'content'));
        $restored = $service->resume(new ResumeRequest($start->sessionId,'en'));
        self::assertSame($end->state,$restored->state);
        self::assertSame($end->payload,$restored->payload);
        $es = $service->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertSame([null,'Fin','Shared'],array_column($es->payload['outputs'],'content'));
    }

    public function testExpiredSessionCannotAdvanceOrResumeAndStoreIsUnchanged(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'expiry-api','root_node_id'=>0,
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>0,'to'=>2]],
        ]);
        $clock=new class implements \ExecKernel\Domain\Engine\TimeProvider {
            public int $timestamp=0;
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@'.$this->timestamp);
            }
        };
        $store=new \ExecKernelApi\Infrastructure\Session\InMemorySessionStore();
        $engine=(new ExecKernelFactory())->build(timeProvider:$clock,sessionTtlSeconds:10);
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'expiry-session');
        $start=$service->start(new StartRequest('expiry-api','es',[]));
        self::assertSame(0,$start->state['created_at']);
        $before=$store->load($start->sessionId)->state->toArray();
        $clock->timestamp=9;
        self::assertSame($before,$service->resume(new ResumeRequest($start->sessionId,'es'))->state);
        $clock->timestamp=10;
        foreach ([
            fn()=> $service->next(new NextRequest($start->sessionId,0,['age'=>20])),
            fn()=> $service->resume(new ResumeRequest($start->sessionId,'es')),
        ] as $operation) {
            try {
                $operation();
                self::fail('Expired state was accepted.');
            } catch (\ExecKernel\Exception\SessionExpiredException $e) {
                self::assertSame('EK-TIME-002',$e->ekCode);
                self::assertSame('ttl',$e->context['reason']);
            }
            self::assertSame($before,$store->load($start->sessionId)->state->toArray());
        }
    }

    public function testOperationEventsAreReleasedOnlyAfterSessionStoreSave(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'event-commit','root_node_id'=>0,
            'nodes'=>[['id'=>0,'is_terminal'=>false],['id'=>2,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>0,'to'=>2]],
        ]);
        $engine=(new ExecKernelFactory())->build();
        $seen=[];
        foreach (['runtime.session_started','engine.transitioned','terminal.reached'] as $event) {
            $engine->on($event,function(array $payload)use(&$seen,$event){$seen[]=$event;});
        }
        $store=new class implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=true;
            public $beforeSave=null;
            public function save(SessionSnapshot $snapshot):void {
                if ($this->beforeSave!==null) { ($this->beforeSave)(); }
                if ($this->fail) { throw new \RuntimeException('store unavailable'); }
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $store->beforeSave=function()use(&$seen){self::assertSame([],$seen);};
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'event-commit-session');
        try {
            $service->start(new StartRequest('event-commit','es',[]));
            self::fail('store failure expected');
        } catch (\RuntimeException $e) {
            self::assertSame('store unavailable',$e->getMessage());
        }
        self::assertSame([],$seen);
        self::assertNull($store->snapshot);
        $store->fail=false;
        $start=$service->start(new StartRequest('event-commit','es',[]));
        self::assertSame(['runtime.session_started'],$seen);
        $seen=[];
        $before=$store->snapshot->state->toArray();
        $store->fail=true;
        try {
            $service->next(new NextRequest($start->sessionId,0,[]));
            self::fail('store failure expected');
        } catch (\RuntimeException $e) {
            self::assertSame('store unavailable',$e->getMessage());
        }
        self::assertSame([],$seen);
        self::assertSame($before,$store->snapshot->state->toArray());
        $store->fail=false;
        $end=$service->next(new NextRequest($start->sessionId,0,[]));
        self::assertSame(['engine.transitioned','terminal.reached'],$seen);
        self::assertSame(2,$store->snapshot->state->currentNodeId);
        self::assertSame('terminal',$end->payload['type']);
    }

    public function testWebhookDeliverySurvivesRequestScopedEngineAndFollowsSavedState(): void
    {
        $loader = new ArrayGraphLoader([
            'graph_code'=>'webhook-api','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
            'outputs'=>[['node_id'=>0,'type'=>'content','content'=>'Fin']],
            'webhooks'=>[['url'=>'https://example.test/api','events'=>[
                'execkernel.node.enter','execkernel.session.update','execkernel.edge.traverse',
                'execkernel.node.terminal','execkernel.rule.block',
            ]]],
        ]);
        $store=new class implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=false;
            public function save(SessionSnapshot $snapshot):void {
                if ($this->fail) { throw new \RuntimeException('save failed'); }
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $sink=new class($store) implements \ExecKernel\Domain\Engine\WebhookDispatcherInterface {
            public array $calls=[];
            public function __construct(private readonly SessionStoreInterface $store) {}
            public function dispatch(array $config,array $payload):void {
                $state=$this->store->load($payload['session_id'])?->state;
                $this->calls[]=['payload'=>$payload,'persisted_node'=>$state?->currentNodeId,
                    'persisted_context'=>$state?->context->all()];
            }
        };
        $service=function()use($loader,$store,$sink) {
            $engine=(new ExecKernelFactory())->build();
            $engine->attachRuntimeListener(new \ExecKernel\Infrastructure\Webhooks\WebhookRuntimeListener(
                $loader->load('webhook-api'),$sink
            ));
            return new ExecKernelSessionService($engine,$loader,$store,fn()=> 'webhook-api-session');
        };
        $start=$service()->start(new StartRequest('webhook-api','es',['age'=>16]));
        self::assertSame(['execkernel.node.enter','execkernel.session.update'],array_column(array_column($sink->calls,'payload'),'event'));
        self::assertSame([-7,-7],array_column($sink->calls,'persisted_node'));
        $sink->calls=[];
        $store->fail=true;
        try {
            $service()->next(new NextRequest($start->sessionId,0,['age'=>20]));
            self::fail('Expected save failure');
        } catch (\RuntimeException $e) {
            self::assertSame('save failed',$e->getMessage());
        }
        self::assertSame([],$sink->calls);
        self::assertSame(-7,$store->snapshot->state->currentNodeId);
        $store->fail=false;
        $end=$service()->next(new NextRequest($start->sessionId,0,['age'=>20]));
        self::assertSame('terminal',$end->payload['type']);
        self::assertSame(['execkernel.edge.traverse','execkernel.session.update','execkernel.node.enter','execkernel.node.terminal'],
            array_column(array_column($sink->calls,'payload'),'event'));
        self::assertSame([0,0,0,0],array_column($sink->calls,'persisted_node'));
        self::assertSame(array_fill(0,4,['age'=>20]),array_column($sink->calls,'persisted_context'));
        self::assertCount(4,array_unique(array_column(array_column($sink->calls,'payload'),'delivery_id')));
        $service()->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertCount(4,$sink->calls);
    }

    public function testTemporalObservationsFollowServicePublicationAndNeverScheduleTasks(): void
    {
        $loader=new ArrayGraphLoader([
            'graph_code'=>'scheduler-api','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[
                ['edge_id'=>0,'rule'=>'time_window','params'=>['start_time'=>'00:00','end_time'=>'23:59']],
                ['edge_id'=>0,'rule'=>'session_age','params'=>['min'=>1]],
            ],
        ]);
        $clock=new class implements \ExecKernel\Domain\Engine\TimeProvider {
            public int $timestamp=0;
            public function now(): \DateTimeImmutable { return new \DateTimeImmutable('@'.$this->timestamp); }
        };
        $store=new class implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=false;
            public function save(SessionSnapshot $snapshot):void {
                if ($this->fail) { throw new \RuntimeException('store unavailable'); }
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $engine=(new ExecKernelFactory())->build(timeProvider:$clock,sessionTtlSeconds:10);
        $observed=[];$external=[];
        foreach (['runtime.temporal.rule_evaluated','runtime.session_expired'] as $event) {
            $engine->on($event,function(array $p)use(&$observed,$event,$store){
                $observed[]=['event'=>$event,'payload'=>$p,'stored_node'=>$store->snapshot?->state->currentNodeId];
            });
        }
        foreach (['SCHED.TIME.WINDOW_OPENED','SCHED.TIME.WINDOW_CLOSED','SCHED.TIME.SESSION_EXPIRED','cron_trigger_fired','task_scheduled'] as $event) {
            $engine->on($event,function()use(&$external,$event){$external[]=$event;});
        }
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'scheduler-api-session');
        $start=$service->start(new StartRequest('scheduler-api','es',[]));
        self::assertSame([],$observed);
        try {
            $service->next(new NextRequest($start->sessionId,0,[]));
            self::fail('Expected age rejection');
        } catch (\ExecKernel\Exception\ExecKernelException $e) {
            self::assertSame('EK-SEC-NAV-002',$e->ekCode);
        }
        self::assertSame([true,false],array_column(array_column($observed,'payload'),'allowed'));
        self::assertSame([-7,-7],array_column($observed,'stored_node'));
        $observed=[];
        $clock->timestamp=1;
        $store->fail=true;
        try {
            $service->next(new NextRequest($start->sessionId,0,[]));
            self::fail('Expected store failure');
        } catch (\RuntimeException $e) { self::assertSame('store unavailable',$e->getMessage()); }
        self::assertSame([],$observed);
        self::assertSame(-7,$store->snapshot->state->currentNodeId);
        $store->fail=false;
        $service->next(new NextRequest($start->sessionId,0,[]));
        self::assertSame([true,true],array_column(array_column($observed,'payload'),'allowed'));
        self::assertSame([0,0],array_column($observed,'stored_node'));
        $clock->timestamp=10;
        try {
            $service->resume(new ResumeRequest($start->sessionId,'es'));
            self::fail('Expected expiration');
        } catch (\ExecKernel\Exception\SessionExpiredException $e) {
            self::assertSame('EK-TIME-002',$e->ekCode);
        }
        self::assertSame(['runtime.temporal.rule_evaluated','runtime.temporal.rule_evaluated','runtime.session_expired'],array_column($observed,'event'));
        self::assertSame('ttl',$observed[2]['payload']['reason']);
        self::assertSame(0,$store->snapshot->state->currentNodeId);
        self::assertSame([],$external);
    }

    public function testMetricsOnlyCountPublishedStateAfterSuccessfulSave(): void
    {
        $loader=new ArrayGraphLoader([
            'graph_code'=>'metrics-api','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'session_age','params'=>['min'=>0]]],
        ]);
        $store=new class implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=true;
            public function save(SessionSnapshot $snapshot):void {
                if ($this->fail) { throw new \RuntimeException('save failed'); }
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $clock=new class implements \ExecKernel\Domain\Engine\TimeProvider {
            public int $timestamp=0;
            public function now():\DateTimeImmutable {return new \DateTimeImmutable('@'.$this->timestamp);}
        };
        $collector=new class($store) implements \ExecKernel\Observability\MetricsAdapterInterface {
            public array $counters=[];
            public array $durations=[];
            public array $gauges=[];
            public array $nodesAtSuccess=[];
            public function __construct(private readonly SessionStoreInterface $store) {}
            public function incrementCounter(string $name,array $labels=[],int $amount=1):void {
                $this->counters[$name]=($this->counters[$name]??0)+$amount;
                if ($name==='ek_navigation_success_total') {$this->nodesAtSuccess[]=$this->store->load('metrics-api-session')?->state->currentNodeId;}
            }
            public function observeHistogram(string $name,float $value,array $labels=[]):void {$this->durations[$name][]=$value;}
            public function setGauge(string $name,float $value,array $labels=[]):void {$this->gauges[$name]=$value;}
        };
        $engine=(new ExecKernelFactory())->build(timeProvider:$clock,metricsCollector:$collector);
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'metrics-api-session');
        try { $service->start(new StartRequest('metrics-api','es',[]));self::fail('Expected save failure'); }
        catch (\RuntimeException $e) {self::assertSame('save failed',$e->getMessage());}
        self::assertSame([],$collector->counters);
        $store->fail=false;
        $start=$service->start(new StartRequest('metrics-api','es',[]));
        self::assertSame(1,$collector->counters['ek_session_started_total']);
        $before=$collector->counters;
        $clock->timestamp=12;
        $store->fail=true;
        try {$service->next(new NextRequest($start->sessionId,0,[]));self::fail('Expected save failure');}
        catch (\RuntimeException $e) {self::assertSame('save failed',$e->getMessage());}
        self::assertSame($before,$collector->counters);
        self::assertSame(-7,$store->snapshot->state->currentNodeId);
        $store->fail=false;
        $service->next(new NextRequest($start->sessionId,0,[]));
        self::assertSame(1,$collector->counters['ek_navigation_success_total']);
        self::assertSame([0],$collector->nodesAtSuccess);
        self::assertSame([12.0],$collector->durations['ek_session_duration_seconds']);
        self::assertSame(0.0,$collector->gauges['ek_session_active_total']);
        $service->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertSame(2,$collector->counters['ek_graph_node_visits_total']);
        self::assertSame(1,$collector->counters['ek_session_finished_total']);
    }

    public function testTraceAndErrorCorrelationAcrossPersistenceAndGraphIdentity():void
    {
        $loader=new ArrayGraphLoader([
            'graph_code'=>'trace-api','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
        ]);
        $trace=new class implements \ExecKernel\Observability\TraceAdapterInterface {
            public string $traceId='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
            public string $spanId='aaaaaaaaaaaaaaaa';
            public array $records=[];
            public function emit(array $record):void {$this->records[]=$record;}
            public function level():string {return 'DEBUG';}
            public function shouldEmit(string $event):bool {return true;}
            public function getCurrentTraceId():?string {return $this->traceId;}
            public function getCurrentSpanId():?string {return $this->spanId;}
        };
        $store=new class($trace) implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=false;
            public function __construct(private object $trace) {}
            public function save(SessionSnapshot $snapshot):void {
                $this->trace->traceId='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
                $this->trace->spanId='bbbbbbbbbbbbbbbb';
                if ($this->fail) {throw new \RuntimeException('store failed');}
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $errors=new class implements \ExecKernel\Observability\ErrorTelemetryEmitterInterface {
            public array $records=[];
            public function emit(array $event):void {$this->records[]=$event;}
        };
        $engine=(new ExecKernelFactory())->build(traceEmitter:$trace,errorTelemetryEmitter:$errors);
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'trace-api-session');
        $start=$service->start(new StartRequest('trace-api','es',['age'=>20]));
        self::assertNotEmpty($trace->records);
        self::assertSame(['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],array_values(array_unique(array_column($trace->records,'trace_id'))));
        self::assertSame(['aaaaaaaaaaaaaaaa'],array_values(array_unique(array_column($trace->records,'span_id'))));
        $before=$trace->records;
        $store->fail=true;
        try {$service->next(new NextRequest($start->sessionId,0,[]));self::fail('Expected store failure');}
        catch (\RuntimeException $e) {self::assertSame('store failed',$e->getMessage());}
        self::assertSame($before,$trace->records);
        self::assertSame(-7,$store->snapshot->state->currentNodeId);
        $store->fail=false;
        try {$service->next(new NextRequest($start->sessionId,0,['age'=>10]));self::fail('Expected blocked rule');}
        catch (\ExecKernel\Exception\ExecKernelException $e) {self::assertSame('EK-SEC-NAV-002',$e->ekCode);}
        self::assertNotEmpty($errors->records);
        foreach ($errors->records as $event) {
            self::assertSame('trace-api',$event['graph_code']);
            self::assertSame('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',$event['trace_id']);
            self::assertSame('bbbbbbbbbbbbbbbb',$event['span_id']);
            self::assertArrayHasKey('operation_id',$event);
            self::assertSame('ExecKernel error',$event['message']);
        }
    }

    public function testOperationalMonitorsCountOnlyPublishedOrRejectedLogicalOperations():void
    {
        $loader=new ArrayGraphLoader([
            'graph_code'=>'monitors-api','root_node_id'=>-7,
            'nodes'=>[['id'=>-7,'is_terminal'=>false],['id'=>0,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-7,'to'=>0]],
            'conditions'=>[['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'age','operator'=>'>=','value'=>18]]],
        ]);
        $d=new \ExecKernel\Domain\Engine\FlowEventsDispatcher();
        $clock=\ExecKernel\Domain\Engine\FixedTimeProvider::fromTimestamp(0);
        $eval=new \ExecKernel\Domain\Engine\ConditionEvaluator([],$d,$clock);
        $nav=new \ExecKernel\Domain\Engine\Navigator($eval,new \ExecKernel\Domain\Engine\CycleBreaker($d),$d);
        $engine=new \ExecKernel\Domain\Engine\ExecKernel($nav,new \ExecKernel\Domain\Engine\PayloadBuilder(),$d,timeProvider:$clock);
        $sink=new \ExecKernel\Domain\Engine\InMemoryMonitorTelemetrySink();
        $rate=new \ExecKernel\Domain\Engine\ErrorRateMonitor(0.5,1,['start','choose'],$sink);
        $d->addMonitor($rate);
        $store=new class implements SessionStoreInterface {
            public ?SessionSnapshot $snapshot=null;
            public bool $fail=true;
            public function save(SessionSnapshot $snapshot):void {
                if ($this->fail) {throw new \RuntimeException('store failed');}
                $this->snapshot=$snapshot;
            }
            public function load(string $sessionId):?SessionSnapshot {return $this->snapshot;}
            public function delete(string $sessionId):void {$this->snapshot=null;}
        };
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=> 'monitor-api-session');
        try {$service->start(new StartRequest('monitors-api','es',['age'=>20]));self::fail('Expected save failure');}
        catch (\RuntimeException $e) {self::assertSame('store failed',$e->getMessage());}
        self::assertSame([],$rate->stats());
        $store->fail=false;
        $start=$service->start(new StartRequest('monitors-api','es',['age'=>20]));
        self::assertSame(1,$rate->stats()[0]['total_count']);
        $store->fail=true;
        try {$service->next(new NextRequest($start->sessionId,0,[]));self::fail('Expected save failure');}
        catch (\RuntimeException $e) {self::assertSame('store failed',$e->getMessage());}
        self::assertSame(1,$rate->stats()[0]['total_count']);
        self::assertSame(-7,$store->snapshot->state->currentNodeId);
        $store->fail=false;
        try {$service->next(new NextRequest($start->sessionId,0,['age'=>10]));self::fail('Expected blocked rule');}
        catch (\ExecKernel\Exception\ExecKernelException $e) {self::assertSame('EK-SEC-NAV-002',$e->ekCode);}
        self::assertSame(2,$rate->stats()[0]['total_count']);
        self::assertSame(1,$rate->stats()[0]['error_count']);
        $service->next(new NextRequest($start->sessionId,0,[]));
        $service->resume(new ResumeRequest($start->sessionId,'es'));
        self::assertSame(3,$rate->stats()[0]['total_count']);
        self::assertSame(1,$rate->stats()[0]['error_count']);
        self::assertSame(0,$store->snapshot->state->currentNodeId);
    }
}
