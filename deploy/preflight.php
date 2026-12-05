<?php

declare(strict_types=1);

use ExecKernelApi\Infrastructure\Deployment\RuntimeConfig;
use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use ExecKernelApi\Infrastructure\Graph\GraphCatalogLoader;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $config = RuntimeConfig::fromEnvironment();
    (new GraphCatalogLoader($config->graphDirectory))->validateAll();
    $pdo = SqliteDatabase::connect($config->databasePath);
    SqliteDatabase::migrate($pdo, dirname(__DIR__) . '/database/migrations');
    SqliteDatabase::assertReady($pdo, dirname(__DIR__) . '/database/migrations');
    echo "ExecKernel: graph catalogue and database ready.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "ExecKernel preflight failed: " . $error::class . "\n");
    exit(1);
}
