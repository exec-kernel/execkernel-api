<?php
declare(strict_types=1);
use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;
require dirname(__DIR__,2).'/vendor/autoload.php';
function check(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
$client=new ExecKernelHttpClient(new Config($argv[1],authToken:trim(file_get_contents($argv[2]))));
check(count($client->inspect('demo-flow')->edges)===1,'inspect');
$s=$client->start('demo-flow',['v'=>1.0]);
check($s->context['v']===1.0,'start type');
$s=$client->resume($s->sessionId);check($s->context['v']===1.0,'readback type');
$t=$client->navigate($s,10);check($t->nodeId===2&&$t->context['v']===1.0,'terminal');
check($client->status($s->sessionId)->nodeStatus==='terminal','status');
check($client->destroy($s->sessionId),'delete');
try{$client->resume($s->sessionId);throw new RuntimeException('missing error');}
catch(ExecKernelException $e){check($e->code()==='EK-SESSION-001'&&($e->details()['http']??null)===404&&isset($e->details()['trace_id']),'public error');}
echo "PHP SDK through real ingress/auth/FPM: PASS\n";
