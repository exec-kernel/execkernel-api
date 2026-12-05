<?php
declare(strict_types=1);

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;

require dirname(__DIR__,2).'/vendor/autoload.php';
function check(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
function expectRemote(callable $operation,string $code,int $http):void {
    try { $operation(); throw new RuntimeException('Missing expected error '.$code); }
    catch(ExecKernelException $e) {
        check($e->code()===$code,'Unexpected FE code: '.$e->code());
        check(($e->details()['http']??null)===$http,'HTTP status');
        check(is_string($e->details()['trace_id']??null)&&$e->details()['trace_id']!=='','Correlation');
    }
}
$client=new ExecKernelHttpClient(new Config($argv[1]??throw new RuntimeException('URL')));
check(count($client->inspect('wire-audit')->edges)===3,'inspect');
$s=$client->start('wire-audit',['n'=>1,'marker'=>1.0,'max'=>PHP_INT_MAX]);
check($s->nodeId===-5&&$s->context['marker']===1.0&&$s->context['max']===PHP_INT_MAX,'typed start wire');
$id=$s->sessionId;
check($client->status($id)->nodeStatus==='active','active status');
$s=$client->navigate($s,0);
check($s->nodeId===0,'signed zero');
expectRemote(fn()=>$client->navigate($s,-9,['n'=>1]),'EK-RULE-403',403);
expectRemote(fn()=>$client->navigate($s,-99),'EK-EDGE-404',400);
check($client->resume($id)->nodeId===0,'failed choice must not advance');
$t=$client->navigate($s,-9,['n'=>1.0]);
check($t->nodeId===8&&$t->isTerminal&&$t->context['n']===1.0&&$t->context['marker']===1.0,'float equality/typed terminal wire');
check($client->status($id)->nodeStatus==='terminal','terminal status');
$restored=$client->resume($id);
check($restored->nodeId===8&&$restored->context['n']===1.0&&$restored->context['marker']===1.0,'restore exact persisted float');
check($client->destroy($id)&&$client->destroy($id),'idempotent deletion');
expectRemote(fn()=>$client->resume($id),'EK-INPUT-400',400);
expectRemote(fn()=>$client->inspect('missing'),'EK-FLOW-404',404);
$pinned=$client->start('wire-audit',['n'=>1.0]);
$pinned=$client->navigate($pinned,0);
check($pinned->context['n']===1.0,'persisted float after first transition');
$pinned=$client->navigate($pinned,-9);
check($pinned->isTerminal&&$pinned->nodeId===8&&$pinned->context['n']===1.0,'strict choice from stored float without re-supply');
check($client->destroy($pinned->sessionId),'cleanup');
echo "PHP HTTP: signed 0/-9, exact integral float response, PHP_INT_MAX, strict int denial and float allowance, legacy error codes, correlation, all six routes OK\n";
