<?php
declare(strict_types=1);

// Isolated HTTP test fixture. Never a deployment entrypoint.
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;

require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__,2).'/src/Http/bootstrap.php';
$db=getenv('EXECKERNEL_SMOKE_DB');
if (!$db) throw new RuntimeException('Missing isolated database');
$g=['graph_code'=>'wire-audit','graph_id'=>52,'graph_version'=>'1.2.0','dsl_version'=>'1.0',
    'root_node_id'=>-5,'default_lang'=>'es','allowed_langs'=>['es'],
    'nodes'=>[['id'=>-5,'is_terminal'=>false],['id'=>0,'is_terminal'=>false],['id'=>8,'is_terminal'=>true],['id'=>9,'is_terminal'=>true]],
    'edges'=>[['id'=>0,'from'=>-5,'to'=>0],['id'=>-9,'from'=>0,'to'=>8],['id'=>-10,'from'=>0,'to'=>9]],
    'conditions'=>[
      ['edge_id'=>-9,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.0]],
      ['edge_id'=>-10,'rule'=>'context_value','params'=>['key'=>'n','operator'=>'==','value'=>1.5]],
    ],
    'labels'=>[['edge_id'=>0,'lang'=>'es','text'=>'Continue'],['edge_id'=>-9,'lang'=>'es','text'=>'Integral float'],['edge_id'=>-10,'lang'=>'es','text'=>'Fractional float']]];
$app = ExecKernelApi\Http\createApp((new ExecKernelFactory())->build(),new ArrayGraphLoader($g),new PdoSessionStore(new PDO('sqlite:'.$db)));
$app->get('/healthz', static function ($request, $response) {
    return $response;
});
$app->run();
