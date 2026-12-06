<?php

declare(strict_types=1);

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;

if (getenv('EXECKERNEL_DEMO_BOOTSTRAP') !== '1') {
    throw new RuntimeException('In-memory demo bootstrap is disabled. Set EXECKERNEL_DEMO_BOOTSTRAP=1 to enable it.');
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';

$projectRoot = dirname(__DIR__, 2);
$config = require $projectRoot . '/resources/graphs/demo.php';
$graphPayload = $config['graph'] ?? [];

$engine = (new ExecKernelFactory())->build();
$loader = new ArrayGraphLoader($graphPayload);
$now = time();
$rootNodeId = $graphPayload['root_node_id'];
$lang = $graphPayload['default_lang'] ?? 'es';
$sessionStore = new InMemorySessionStore([
    'demo-session' => new SessionSnapshot(
        'demo-session',
        new SessionState(
            $graphPayload['graph_code'],
            $rootNodeId,
            new Context([]),
            new History([], [$rootNodeId]),
            $now,
            $now,
            $now,
            $graphPayload['graph_version'] ?? null,
            $graphPayload['dsl_version'] ?? null,
            flowId: $graphPayload['graph_id'] ?? null,
        ),
        $lang,
    ),
]);

return ExecKernelApi\Http\createApp($engine, $loader, $sessionStore);
