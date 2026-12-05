<?php
declare(strict_types=1);
namespace ExecKernelApi\Tests\Application\Services;

use ExecKernel\Exception\{DependencyFailureException,SessionPersistenceConflictException};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Dto\{StartRequest,NextRequest};
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;

final class PersistenceConfirmationAuditTest extends TestCase {
    private function loader():ArrayGraphLoader {return new ArrayGraphLoader(['graph_code'=>'fixture','root_node_id'=>0,'nodes'=>[['id'=>0],['id'=>1,'is_terminal'=>true]],'edges'=>[['id'=>-7,'from'=>0,'to'=>1]]]);}
    public function testDroppedWriteNeverPublishesStart():void {
        $store=new class implements SessionStoreInterface {
            public function save(SessionSnapshot $snapshot):void{}
            public function load(string $sessionId):?SessionSnapshot{return null;}
            public function delete(string $sessionId):void{}
        };
        $seen=0;$engine=(new ExecKernelFactory())->build();$engine->on('runtime.session_started',function()use(&$seen){++$seen;});
        $service=new ExecKernelSessionService($engine,$this->loader(),$store,fn()=>'s');
        try{$service->start(new StartRequest('fixture',null,null));self::fail('Dropped save returned success');}catch(DependencyFailureException){}
        self::assertSame(0,$seen);
    }
    public function testIdCollisionNeverOverwritesOrPublishes():void {
        $store=new InMemorySessionStore();$seen=0;$engine=(new ExecKernelFactory())->build();
        $engine->on('runtime.session_started',function()use(&$seen){++$seen;});
        $service=new ExecKernelSessionService($engine,$this->loader(),$store,fn()=>'s');
        $first=$service->start(new StartRequest('fixture',null,['n'=>1]));
        try{$service->start(new StartRequest('fixture',null,['n'=>2]));self::fail('Collision acknowledged');}catch(SessionPersistenceConflictException){}
        self::assertSame($first->state,$store->load('s')->state->toArray());self::assertSame(1,$seen);
    }
    public function testStaleTransitionDoesNotPublishAndCannotResurrectDeletedSession():void {
        $store=new InMemorySessionStore();
        $engine=(new ExecKernelFactory())->build();
        $seen=0;$engine->on('engine.transitioned',function()use(&$seen){++$seen;});
        $graph=$this->loader()->load('fixture');
        $loader=$this->createMock(\ExecKernel\Domain\Graph\GraphLoaderInterface::class);
        $calls=0;
        $loader->method('load')->willReturnCallback(function()use($store,$graph,&$calls){
            if(++$calls===2)$store->delete('s');
            return $graph;
        });
        $service=new ExecKernelSessionService($engine,$loader,$store,fn()=>'s');
        $service->start(new StartRequest('fixture',null,null));
        try{$service->next(new NextRequest('s',-7,null));self::fail('Deleted state resurrected');}catch(SessionPersistenceConflictException){}
        self::assertNull($store->load('s'));self::assertSame(0,$seen);
    }

    public function testReadAndNextUsePinnedRevisionOrRejectWithoutMutation():void {
        $definition=['graph_code'=>'fixture','graph_version'=>'1.2.0','dsl_version'=>'1.0','root_node_id'=>0,
            'nodes'=>[['id'=>0],['id'=>1,'is_terminal'=>true]],'edges'=>[['id'=>-7,'from'=>0,'to'=>1]]];
        $old=(new ArrayGraphLoader($definition))->load('fixture');
        $definition['graph_version']='1.3.0';
        $active=(new ArrayGraphLoader($definition))->load('fixture');
        $store=new InMemorySessionStore();
        $start=new ExecKernelSessionService((new ExecKernelFactory())->build(),new ArrayGraphLoader(array_replace($definition,['graph_version'=>'1.2.0'])),$store,fn()=>'s');
        $start->start(new StartRequest('fixture',null,null));$before=$store->load('s');
        $loader=$this->createMock(\ExecKernel\Domain\Graph\GraphLoaderInterface::class);$loader->method('load')->willReturn($active);
        $service=new ExecKernelSessionService((new ExecKernelFactory())->build(),$loader,$store);
        foreach([fn()=>$service->status('s'),fn()=>$service->resume(new \ExecKernelApi\Application\Dto\ResumeRequest('s',null)),fn()=>$service->next(new NextRequest('s',-7,null))] as $operation) {
            try{$operation();self::fail('Active graph substituted for pinned revision');}
            catch(\ExecKernel\Exception\VersionCompatibilityException){}
            self::assertSame($before,$store->load('s'));
        }
        $policy=new class($old) implements \ExecKernel\Domain\Versioning\SessionVersionUpgradePolicyInterface {
            public function __construct(private \ExecKernel\Domain\Graph\Graph $old){}
            public function resolve(\ExecKernel\Domain\Versioning\SessionVersionMismatch $mismatch):\ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision {
                return \ExecKernel\Domain\Versioning\SessionVersionUpgradeDecision::allow($this->old);
            }
        };
        $service=new ExecKernelSessionService((new ExecKernelFactory())->build(versionUpgradePolicy:$policy),$loader,$store);
        self::assertSame('active',$service->status('s')['node_status']);
        self::assertSame('1.2.0',$service->resume(new \ExecKernelApi\Application\Dto\ResumeRequest('s',null))->state['graph_version']);
        $end=$service->next(new NextRequest('s',-7,null));
        self::assertSame('1.2.0',$end->state['graph_version']);self::assertSame(1,$end->state['current_node']);
        self::assertSame('1.2.0',$store->load('s')->state->graphVersion);
    }
}
