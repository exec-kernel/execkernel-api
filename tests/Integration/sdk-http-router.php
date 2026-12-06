<?php
declare(strict_types=1);

// Disposable HTTP fixture; never use as production entry point.
use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/src/Http/bootstrap.php';

$db = getenv('EXECKERNEL_SMOKE_DB');
if ($db === false || $db === '') {
    throw new RuntimeException('EXECKERNEL_SMOKE_DB is required');
}
$pdo = new PDO('sqlite:' . $db);
$config = require dirname(__DIR__, 2) . '/resources/graphs/demo.php';
$app = ExecKernelApi\Http\createApp(
    (new ExecKernelFactory())->build(),
    new ArrayGraphLoader($config['graph']),
    new PdoSessionStore($pdo),
);
$app->get('/healthz', static function ($request, $response) {
    return $response;
});
$app->run();
