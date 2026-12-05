<?php
declare(strict_types=1);

// Multi-process fixture, isolated SQLite file and synchronization files only.
use ExecKernel\Domain\Graph\{Graph,GraphLoaderInterface};
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\SessionStore\HmacSessionIntegritySigner;
use ExecKernelApi\Application\Dto\StartRequest;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use ExecKernelApi\Http\Middleware\ExecKernelErrorMapper;
use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;
use Slim\Psr7\Factory\{ServerRequestFactory,StreamFactory};

require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__,2).'/src/Http/bootstrap.php';
function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
$dir=$argv[1]??throw new RuntimeException('Isolated fixture directory required');
$mode=$argv[2]??throw new RuntimeException('mode required');
$graphDefinition=['graph_code'=>'race-fixture','graph_version'=>'1.2.0','dsl_version'=>'1.0','root_node_id'=>-5,
    'nodes'=>[['id'=>-5],['id'=>0,'is_terminal'=>true],['id'=>9,'is_terminal'=>true]],
    'edges'=>[['id'=>0,'from'=>-5,'to'=>0],['id'=>-7,'from'=>-5,'to'=>9]],
    'conditions'=>[
        ['edge_id'=>0,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
        ['edge_id'=>-7,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
    ]];
$loader=new ArrayGraphLoader($graphDefinition);
$pdo=SqliteDatabase::connect($dir.'/sessions.sqlite');
if($mode==='seed')SqliteDatabase::migrate($pdo,dirname(__DIR__,2).'/database/migrations');
$store=new PdoSessionStore($pdo,integrity:new HmacSessionIntegritySigner('synthetic-ex16-c-fixture-key'));
$engine=(new ExecKernelFactory())->build();
if($mode==='seed'){
    $service=new ExecKernelSessionService($engine,$loader,$store,fn()=>'race-session');
    $start=$service->start(new StartRequest('race-fixture',null,['n'=>1.0]));
    $s=$store->load('race-session');
    check($s->state->context->get('n')===1.0&&$s->state->currentNodeId===-5,'seed exact');
    file_put_contents($dir.'/seed-token',$s->writeVersion);
    echo "seed: signed typed state, root -5 and generation saved\n";exit;
}
if($mode==='verify'){
    $results=[];
    foreach(['a','b'] as $worker)$results[]=json_decode(file_get_contents($dir.'/result-'.$worker.'.json'),true,512,JSON_THROW_ON_ERROR);
    $status=array_column($results,'status');sort($status);
    check($status===[200,409],'expected one commit and one conflict');
    check(array_sum(array_column($results,'events'))===1,'exactly one transition event');
    $s=$store->load('race-session');$winner=$results[$results[0]['status']===200?0:1];
    check($s->state->currentNodeId===$winner['node']&&$s->state->context->get('n')===1.0,'winner exact after reconnect');
    check($s->state->history->edges()===[($winner['node']===0?0:-7)]&&$s->state->graphVersion==='1.2.0','history/pin');
    check($s->writeVersion!==file_get_contents($dir.'/seed-token'),'write token changed');
    check($pdo->query('PRAGMA integrity_check')->fetchColumn()==='ok','SQLite integrity');
    echo "verify: one HTTP 200, one EK-STATE-007/409, exactly one transition event, signed float and complete history retained across processes\n";exit;
}
check(in_array($mode,['a','b'],true),'worker mode');
$edge=$mode==='a'?0:-7;$seen=0;
$engine->on('engine.transitioned',function()use(&$seen){++$seen;});
$graph=$loader->load('race-fixture');
// ExecKernelSessionService has already loaded the snapshot before loader->load().
$barrier=new class($graph,$dir,$mode) implements GraphLoaderInterface {
    public function __construct(private Graph $graph,private string $dir,private string $mode){}
    public function load(string|int $graphCode):Graph {
        file_put_contents($this->dir.'/ready-'.$this->mode,'ready');
        $other=$this->dir.'/ready-'.($this->mode==='a'?'b':'a');
        $deadline=microtime(true)+10;
        while(!is_file($other)){
            if(microtime(true)>$deadline)throw new RuntimeException('Barrier timeout');
            usleep(10000);clearstatcache(true,$other);
        }
        return $this->graph;
    }
};
$app=ExecKernelApi\Http\createApp($engine,$barrier,$store);
$req=(new ServerRequestFactory())->createServerRequest('POST','/execkernel/session/next')
    ->withHeader('Content-Type','application/json')->withHeader('X-Trace-Id','race-'.$mode)
    ->withBody((new StreamFactory())->createStream(json_encode(['session_id'=>'race-session','edge_id'=>$edge],JSON_THROW_ON_ERROR)));
$res=$app->handle($req);$body=json_decode((string)$res->getBody(),true,512,JSON_THROW_ON_ERROR);
$status=$res->getStatusCode();
if($status===200){
    check($body['state']['context']['n']===1.0&&$seen===1,'winner exact wire/event');
    $result=['status'=>200,'events'=>$seen,'node'=>$body['state']['current_node']];
}else{
    check($status===409&&$body['error']['code']==='EK-STATE-007'&&$seen===0,'loser conflict and no event');
    check($body['error']['details']['trace_id']==='race-'.$mode,'conflict correlation');
    check(array_keys($body['error']['details'])===['http','trace_id'],'no hash leaks');
    $result=['status'=>$status,'events'=>$seen,'node'=>null];
}
file_put_contents($dir.'/result-'.$mode.'.json',json_encode($result,JSON_THROW_ON_ERROR));
echo $mode.' '.json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
