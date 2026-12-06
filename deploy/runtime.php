<?php

declare(strict_types=1);

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernelApi\Http\Middleware\DeploymentAccessMiddleware;
use ExecKernelApi\Infrastructure\Deployment\RuntimeConfig;
use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use ExecKernelApi\Infrastructure\Graph\GraphCatalogLoader;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/src/Http/bootstrap.php';

try {
    $config = RuntimeConfig::fromEnvironment();
    $loader = new GraphCatalogLoader($config->graphDirectory);
    if (!is_file($config->databasePath)) throw new RuntimeException('Session database unavailable.');
    $pdo = SqliteDatabase::connect($config->databasePath);
    SqliteDatabase::assertReady($pdo, dirname(__DIR__) . '/database/migrations');
    $app = ExecKernelApi\Http\createApp(
        (new ExecKernelFactory())->build(performanceBudget: $config->performanceBudget),
        $loader,
        new PdoSessionStore($pdo, ttlSeconds: $config->ttlSeconds),
        shouldApplyRateLimit: static fn (ServerRequestInterface $request): bool => false,
    );
    $app->get('/healthz', static function (ServerRequestInterface $request, ResponseInterface $response) use ($loader): ResponseInterface {
        try { $loader->validateAll(); }
        catch (Throwable) {
            $response->getBody()->write('{"status":"unavailable"}');
            return $response->withStatus(503)->withHeader('Content-Type','application/json');
        }
        $response->getBody()->write('{"status":"ok"}');
        return $response->withHeader('Content-Type', 'application/json');
    });
    $app->add(new DeploymentAccessMiddleware($config->apiToken));
    $app->run();
} catch (Throwable $error) {
    // Do not expose configuration, secrets, paths or stack traces over HTTP.
    error_log('ExecKernel deployment bootstrap failed: ' . $error::class);
    $trace = bin2hex(random_bytes(16));
    http_response_code(503);
    header('Content-Type: application/json');
    header('X-Trace-Id: ' . $trace);
    echo json_encode(['error' => ['code' => 'EK-ENGINE-500', 'message' => 'Service unavailable', 'details' => ['http' => 503, 'trace_id' => $trace]]], JSON_THROW_ON_ERROR);
}
