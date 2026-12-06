<?php
declare(strict_types=1);
namespace ExecKernelApi\Tests\Http;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Http\Middleware\{DeploymentAccessMiddleware,ExecKernelLoggingMiddleware,ExecKernelRateLimitMiddleware};
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ServerRequestInterface,ResponseInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\{ServerRequestFactory,ResponseFactory,StreamFactory};
use Slim\Psr7\Response;
use function ExecKernelApi\Http\createApp;

final class OperationsBoundaryAuditTest extends TestCase
{
    protected function setUp():void { require_once dirname(__DIR__,2).'/src/Http/bootstrap.php'; }
    private function app(?EndpointMetricsRegistry $metrics=null):\Slim\App {
        return createApp((new ExecKernelFactory())->build(),new ArrayGraphLoader(['graph_code'=>'ops','root_node_id'=>0,
            'nodes'=>[['id'=>0],['id'=>1,'is_terminal'=>true]],'edges'=>[['id'=>-7,'from'=>0,'to'=>1]]]),new InMemorySessionStore(),$metrics);
    }
    private function request(string $method,string $path,string $raw='',array $headers=[]):ServerRequestInterface {
        $r=(new ServerRequestFactory())->createServerRequest($method,$path)->withBody((new StreamFactory())->createStream($raw));
        foreach($headers as $key=>$value)$r=$r->withHeader($key,$value);
        return $r;
    }
    private function handler():RequestHandlerInterface {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request):ResponseInterface { return new Response(200); }
        };
    }
    public function testMetricsAggregateTemplatesAndNeverRecordOpaqueIdsOrUnknownPath():void {
        $metrics=new EndpointMetricsRegistry();$app=$this->app($metrics);
        foreach(['secret-id-one','secret-id-two'] as $id){
            $r=$app->handle($this->request('GET',"/execkernel/sessions/$id/status"));
            self::assertSame(404,$r->getStatusCode());
        }
        $app->handle($this->request('GET','/unknown/synthetic-private'));
        self::assertSame(2,$metrics->counts()['GET /execkernel/sessions/{session_id}/status 404']??0);
        self::assertSame(1,$metrics->counts()['GET <unmatched> 404']??0);
        self::assertStringNotContainsString('secret-id',json_encode($metrics->counts()));
        self::assertStringNotContainsString('synthetic-private',json_encode($metrics->counts()));
    }
    public function testLogUsesSafeRouteTemplateAndContainsNoSessionIdentifier():void {
        $entries=[];$logger=new ExecKernelLoggingMiddleware(function($entry)use(&$entries){$entries[]=$entry;});
        $logger->process($this->request('DELETE','/execkernel/session/synthetic-private'),$this->handler());
        self::assertSame('/execkernel/session/{session_id}',$entries[0]['endpoint']);
        self::assertStringNotContainsString('synthetic-private',json_encode($entries));
    }
    public function testLoggerFailureCannotReplaceSuccessfulResponse():void {
        $logger=new ExecKernelLoggingMiddleware(static function(){throw new \RuntimeException('sink unavailable');});
        self::assertSame(200,$logger->process($this->request('GET','/healthz'),$this->handler())->getStatusCode());
    }
    public function testInvalidOrAmbiguousTraceIsReplacedOnSuccessAndRoutingError():void {
        $app=$this->app();
        foreach([['bad trace'],['one','two'],[str_repeat('a',129)]] as $values){
            foreach([['POST','/execkernel/session/start','{"flow":"ops"}'],['GET','/absent','']] as [$method,$path,$raw]){
                $r=$app->handle($this->request($method,$path,$raw,['X-Trace-Id'=>$values]));
                $trace=$r->getHeaderLine('X-Trace-Id');
                $body=json_decode((string)$r->getBody(),true,512,JSON_THROW_ON_ERROR);
                self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D',$trace);
                self::assertSame($trace,$body['trace_id']??$body['error']['details']['trace_id']);
            }
        }
    }
    public function testRateLimiterUsesSameCanonicalSessionIdentityAsDto():void {
        $limit=new ExecKernelRateLimitMiddleware(new ResponseFactory(),1,60);
        $handler=$this->handler();
        $first=$limit->process($this->request('POST','/execkernel/session/next','{"session_id":"s"}'),$handler);
        $second=$limit->process($this->request('POST','/execkernel/session/next','{"session_id":"  s  "}'),$handler);
        self::assertSame(200,$first->getStatusCode());self::assertSame(429,$second->getStatusCode());
    }
    public function testExpiredRateBucketsAreRemovedAndCapacityIsBounded():void {
        $now=100;$limit=new ExecKernelRateLimitMiddleware(new ResponseFactory(),1,10,clock:static function()use(&$now){return $now;});
        $handler=$this->handler();
        for($i=0;$i<4097;$i++){
            $res=$limit->process($this->request('POST','/execkernel/session/next',json_encode(['session_id'=>'s'.$i])),$handler);
        }
        self::assertSame(429,$res->getStatusCode());
        $now=111;
        self::assertSame(200,$limit->process($this->request('POST','/execkernel/session/next','{"session_id":"new"}'),$handler)->getStatusCode());
        $p=new \ReflectionProperty($limit,'requestsBySession');
        self::assertCount(1,$p->getValue($limit));
    }
}
