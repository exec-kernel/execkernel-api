<?php
declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernel\Domain\Session\{Context,History,SessionState};
use ExecKernel\Exception\MalformedRequestException;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Http\Middleware\{ExecKernelErrorMapper,TraceIdMiddleware};
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseInterface,ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Psr7\Factory\{ServerRequestFactory,StreamFactory};
use Slim\Psr7\Response;
use function ExecKernelApi\Http\createApp;

final class HttpBoundaryAuditTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__,2).'/src/Http/bootstrap.php';
    }

    private function definition(): array
    {
        return ['graph_code'=>'boundary','graph_id'=>42,'graph_version'=>'1.2.0','dsl_version'=>'1.0',
            'root_node_id'=>-5,'default_lang'=>'es','allowed_langs'=>['es'],
            'nodes'=>[['id'=>-5,'is_terminal'=>false],['id'=>0,'is_terminal'=>false],['id'=>8,'is_terminal'=>true]],
            'edges'=>[['id'=>0,'from'=>-5,'to'=>0],['id'=>-9,'from'=>0,'to'=>8]],
            'conditions'=>[['edge_id'=>-9,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]]],
            'labels'=>[['edge_id'=>0,'lang'=>'es','text'=>'Continue'],['edge_id'=>-9,'lang'=>'es','text'=>'Finish']]];
    }

    private function app(?SessionStoreInterface $store=null,?GraphLoaderInterface $loader=null): App
    {
        return createApp((new ExecKernelFactory())->build(),$loader??new ArrayGraphLoader($this->definition()),$store??new InMemorySessionStore());
    }

    private function call(App $app,string $path,string $raw='',string $method='POST'): array
    {
        $req=(new ServerRequestFactory())->createServerRequest($method,$path)
            ->withHeader('Content-Type','application/json')->withHeader('X-Trace-Id','audit-b')
            ->withBody((new StreamFactory())->createStream($raw));
        $res=$app->handle($req);
        $p=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);
        self::assertSame('audit-b',$res->getHeaderLine('X-Trace-Id'));
        self::assertSame('audit-b',$p['trace_id']??$p['error']['details']['trace_id']);
        return [$res->getStatusCode(),$p,(string)$res->getBody()];
    }

    public function testExactTypedWireAndSignedIdsAcrossAllSixRoutes():void
    {
        $store=new InMemorySessionStore();$app=$this->app($store);
        [$http,$inspect]=$this->call($app,'/execkernel/graph/inspect','{"flow":42}');
        self::assertSame(200,$http);self::assertSame([0,-9],array_column($inspect['edges'],'id'));
        [$http,$start,$raw]=$this->call($app,'/execkernel/session/start','{"flow":"boundary","context":{"n":1.0,"z":-0.0,"m":9223372036854775807}}');
        self::assertSame(200,$http);self::assertSame(-5,$start['state']['current_node']);
        self::assertSame(1.0,$start['state']['context']['n']);
        self::assertStringContainsString('"z":-0.0',$raw);
        self::assertSame(PHP_INT_MAX,$start['state']['context']['m']);
        $id=$start['session_id'];
        self::assertSame($store->load($id)->state->toArray(),$start['state']);
        [$http,$next]=$this->call($app,'/execkernel/session/next',json_encode(['session_id'=>$id,'edge_id'=>0],JSON_THROW_ON_ERROR));
        self::assertSame(200,$http);self::assertSame(0,$next['state']['current_node']);
        self::assertSame(1.0,$next['state']['context']['n']);
        [$http,$end]=$this->call($app,'/execkernel/session/next',json_encode(['session_id'=>$id,'edge_id'=>-9],JSON_THROW_ON_ERROR));
        self::assertSame(200,$http);self::assertSame(8,$end['state']['current_node']);self::assertSame([0,-9],$end['state']['history']['edges']);
        [$http,$status]=$this->call($app,"/execkernel/sessions/$id/status",'','GET');
        self::assertSame(200,$http);self::assertSame('terminal',$status['node_status']);
        [$http,$resume]=$this->call($app,'/execkernel/session/resume',json_encode(['session_id'=>$id],JSON_THROW_ON_ERROR));
        self::assertSame(200,$http);self::assertSame($end['state'],$resume['state']);
        foreach([1,2] as $_){[$http,$deleted]=$this->call($app,"/execkernel/session/$id",'','DELETE');self::assertSame(200,$http);self::assertTrue($deleted['deleted']);}
        self::assertNull($store->load($id));
    }

    public static function invalidBodies():iterable
    {
        yield 'duplicate selector'=>['/execkernel/session/start','{"flow":"other","flow":"boundary"}'];
        yield 'escaped duplicate selector'=>['/execkernel/graph/inspect','{"fl\\u006fw":"other","flow":"boundary"}'];
        yield 'duplicate context'=>['/execkernel/session/start','{"flow":"boundary","context":{"n":1,"n":1.0}}'];
        yield 'overflow context int'=>['/execkernel/session/start','{"flow":"boundary","context":{"n":9223372036854775808}}'];
        yield 'underflow context int'=>['/execkernel/session/start','{"flow":"boundary","context":{"n":-9223372036854775809}}'];
        yield 'nonzero float underflow'=>['/execkernel/session/start','{"flow":"boundary","context":{"n":1e-999}}'];
        yield 'nonfinite context'=>['/execkernel/session/start','{"flow":"boundary","context":{"n":1e999}}'];
        yield 'null language'=>['/execkernel/session/start','{"flow":"boundary","lang":null}'];
        yield 'unknown language'=>['/execkernel/session/start','{"flow":"boundary","lang":"xx"}','EK-META-003'];
        yield 'reserved context'=>['/execkernel/session/start','{"flow":"boundary","context":{"_integrity":"synthetic-private"}}','EK-SEC-CTX-001'];
        $context=[];for($i=0;$i<129;$i++)$context['k'.$i]=$i;
        yield 'context budget'=>['/execkernel/session/start',json_encode(['flow'=>'boundary','context'=>$context],JSON_THROW_ON_ERROR),'EK-PERF-003'];
    }

    #[DataProvider('invalidBodies')]
    public function testInvalidInputsAreClientErrorsBeforePersistence(string $path,string $raw,string $code='EK-INPUT-400'):void
    {
        $store=$this->createMock(SessionStoreInterface::class);
        $store->expects(self::never())->method('save');
        [$http,$p,$wire]=$this->call($this->app($store),$path,$raw);
        self::assertSame(400,$http);self::assertSame($code,$p['error']['code']);
        self::assertStringNotContainsString('synthetic-private',$wire);
    }

    public function testValidEscapedStringsAndIntegerLimitsRemainExact():void
    {
        $app=$this->app();
        $context=['minimum'=>PHP_INT_MIN,'quoted'=>'{"n":1e999,"n":2}','zero'=>0.0,'negative'=>-0.0,'tiny'=>1e-100];
        [$http,$p,$wire]=$this->call($app,'/execkernel/session/start',json_encode(['flow'=>'boundary','context'=>$context],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        self::assertSame(200,$http);self::assertSame($context,$p['state']['context']);
        self::assertStringContainsString('"negative":-0.0',$wire);
    }

    public function testDuplicateSessionSelectorCannotAdvance():void
    {
        $store=new InMemorySessionStore();
        $app=createApp((new ExecKernelFactory())->build(),new ArrayGraphLoader($this->definition()),$store);
        [$http,$start]=$this->call($app,'/execkernel/session/start','{"flow":"boundary"}');
        self::assertSame(200,$http);$id=$start['session_id'];
        [$http]=$this->call($app,'/execkernel/session/next','{"session_id":"other","session_id":"'.$id.'","edge_id":0}');
        self::assertSame(400,$http);self::assertSame(-5,$store->load($id)->state->currentNodeId);
        [$http,$next]=$this->call($app,'/execkernel/session/next','{"session_id":"'.$id.'","edge_id":0}');
        self::assertSame(200,$http);self::assertSame(0,$next['state']['current_node']);
    }

    public function testRepeatedReadsDoNotImposeAnApplicationRequestQuota():void
    {
        $app=$this->app();
        [$http,$start]=$this->call($app,'/execkernel/session/start','{"flow":"boundary"}');
        self::assertSame(200,$http);
        $id=$start['session_id'];
        $request=json_encode(['session_id'=>$id],JSON_THROW_ON_ERROR);
        for($i=0;$i<40;$i++){
            [$http,$resumed]=$this->call($app,'/execkernel/session/resume',$request);
            self::assertSame(200,$http);
            self::assertSame($start['state']['current_node'],$resumed['state']['current_node']);
            self::assertSame($start['state']['history'],$resumed['state']['history']);
        }
        [$http,$next]=$this->call($app,'/execkernel/session/next',json_encode(['session_id'=>$id,'edge_id'=>0],JSON_THROW_ON_ERROR));
        self::assertSame(200,$http);
        self::assertSame(0,$next['state']['current_node']);
    }

    public function testEngineTransitionLimitStillReturnsFunctional429():void
    {
        $engine=(new ExecKernelFactory())->build(
            securityPolicy:new \ExecKernel\Domain\Security\FlowSecurityPolicy(
                transitionRateLimit:new \ExecKernel\Domain\Security\TransitionRateLimit(1,60),
            ),
            timeProvider:\ExecKernel\Domain\Engine\FixedTimeProvider::fromTimestamp(1700000000),
        );
        $store=new InMemorySessionStore();
        $app=createApp($engine,new ArrayGraphLoader($this->definition()),$store);
        [$http,$start]=$this->call($app,'/execkernel/session/start','{"flow":"boundary"}');
        self::assertSame(200,$http);
        $id=$start['session_id'];
        [$http,$response]=$this->call($app,'/execkernel/session/next',json_encode(['session_id'=>$id,'edge_id'=>0],JSON_THROW_ON_ERROR));
        self::assertSame(429,$http);
        self::assertSame('EK-SEC-POL-003',$response['error']['code']);
        self::assertSame(429,$response['error']['details']['http']);
        self::assertSame(-5,$store->load($id)->state->currentNodeId);
        [$http,$resume]=$this->call($app,'/execkernel/session/resume',json_encode(['session_id'=>$id],JSON_THROW_ON_ERROR));
        self::assertSame(200,$http);
        self::assertSame(-5,$resume['state']['current_node']);
    }

    public function testExplicitNullLanguageOnResumeIsNotOmission():void
    {
        $app=$this->app();
        [$http,$start]=$this->call($app,'/execkernel/session/start','{"flow":"boundary"}');
        self::assertSame(200,$http);
        [$http,$p]=$this->call($app,'/execkernel/session/resume',json_encode(['session_id'=>$start['session_id'],'lang'=>null],JSON_THROW_ON_ERROR));
        self::assertSame(400,$http);self::assertSame('lang must be a string when provided',$p['error']['message']);
    }

    public function testWrongLoaderIdentityRejectedForStartAndInspect():void
    {
        $graph=(new ArrayGraphLoader($this->definition()))->load('boundary');
        $loader=$this->createMock(GraphLoaderInterface::class);$loader->method('load')->willReturn($graph);
        $store=$this->createMock(SessionStoreInterface::class);$store->expects(self::never())->method('save');
        $app=$this->app($store,$loader);
        foreach(['/execkernel/session/start','/execkernel/graph/inspect'] as $path){
            [$http,$p]=$this->call($app,$path,'{"flow":"wrong"}');
            self::assertSame(404,$http);self::assertSame('EK-API-004',$p['error']['code']);
        }
    }

    public function testStatusDoesNotReadAnotherGraphRevision():void
    {
        $g=$this->definition();
        $state=new SessionState('boundary',-5,new Context([]),new History([],[-5]),100,100,100,'1.1.0','1.0',42);
        $store=new InMemorySessionStore(['s'=>new SessionSnapshot('s',$state,'es')]);
        [$http,$p]=$this->call($this->app($store),'/execkernel/sessions/s/status','','GET');
        self::assertSame(500,$http);self::assertSame('EK-ENGINE-500',$p['error']['code']);
        self::assertSame($state->toArray(),$store->load('s')->state->toArray());
    }

    public function testWrongSessionReturnedFromStoreIsNotAccepted():void
    {
        $state=new SessionState('boundary',-5,new Context([]),new History([],[-5]),100,100,100,'1.2.0','1.0',42);
        $store=$this->createMock(SessionStoreInterface::class);
        $store->method('load')->willReturn(new SessionSnapshot('other',$state,'es'));
        $store->expects(self::never())->method('save');
        [$http,$p]=$this->call($this->app($store),'/execkernel/session/resume','{"session_id":"s"}');
        self::assertSame(500,$http);self::assertSame('EK-ENGINE-500',$p['error']['code']);
    }

    public function testTraceProjectionPreservesJsonObjectsAndIntegralFloats():void
    {
        $handler=new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request):ResponseInterface {
                $r=new Response();$r->getBody()->write('{"empty":{},"numeric":{"0":"v"},"float":1.0,"array":[]}');
                return $r->withHeader('Content-Type','application/json');
            }
        };
        $req=(new ServerRequestFactory())->createServerRequest('GET','/')->withHeader('X-Trace-Id','audit-b');
        $res=(new TraceIdMiddleware())->process($req,$handler);
        $body=json_decode((string)$res->getBody(),false,512,JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class,$body->empty);
        self::assertInstanceOf(\stdClass::class,$body->numeric);
        self::assertSame(1.0,$body->float);
        self::assertSame([],$body->array);
    }

    public function testErrorMapperDoesNotExposeArbitraryExceptionMessages():void
    {
        $mapper=new ExecKernelErrorMapper();
        foreach([new \InvalidArgumentException('synthetic-private'),new MalformedRequestException('synthetic-private')] as $error){
            $mapping=$mapper->map($error);
            self::assertSame(400,$mapping['http']);
            self::assertStringNotContainsString('synthetic-private',$mapping['message']);
        }
    }
}
