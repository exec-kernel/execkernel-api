<?php
declare(strict_types=1);

use ExecKernel\Client\ExecKernelHttpClient;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function verify(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$baseUrl = $argv[1] ?? throw new RuntimeException('Base URL required');
$client = new ExecKernelHttpClient(new Config($baseUrl));
$graph = $client->inspect('demo-flow');
verify(count($graph->nodes) === 2 && count($graph->edges) === 1 && count($graph->labels) === 2, 'inspect');
$session = $client->start('demo-flow');
verify($session->nodeId === 1 && !$session->isTerminal, 'start without context');
verify($client->status($session->sessionId)->nodeStatus === 'active', 'active status');
$terminal = $client->navigate($session, 10, ['step' => 'php']);
verify($terminal->nodeId === 2 && $terminal->isTerminal && $terminal->context['step'] === 'php', 'next');
verify($client->status($session->sessionId)->nodeStatus === 'terminal', 'terminal status');
verify($client->resume($session->sessionId)->nodeId === 2, 'resume across HTTP requests');
verify($client->destroy($session->sessionId), 'destroy');
foreach ([
    ['EK-SESSION-001', 404, fn () => $client->status($session->sessionId)],
    ['EK-API-004', 404, fn () => $client->inspect('missing-flow')],
] as [$code, $http, $operation]) {
    try {
        $operation();
        throw new RuntimeException('Expected remote error: ' . $code);
    } catch (ExecKernelException $error) {
        verify($error->code() === $code, 'EK-CODE: ' . $error->code());
        verify(($error->details()['http'] ?? null) === $http, 'HTTP error detail');
        verify(!empty($error->details()['trace_id']), 'trace ID');
    }
}
echo "PHP SDK: inspect, start, next, active/terminal status, resume, delete, 404 domain errors with trace — OK\n";
