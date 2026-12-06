<?php

declare(strict_types=1);

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use ExecKernelApi\Infrastructure\Session\NullSessionStore;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';

if (!isset($execKernelDependencies)) {
    throw new RuntimeException('ExecKernel bootstrap misconfigured: define $execKernelDependencies with required keys [engine, loader] before requiring src/Http/app.php.');
}

$validatedDependencies = (new class () {
    /**
     * @param mixed $dependencies
     *
     * @return array{engine: ExecKernel, loader: GraphLoaderInterface, session_store: ?SessionStoreInterface, metrics_registry: ?EndpointMetricsRegistry}
     */
    public function validate(mixed $dependencies): array
    {
        if (!is_array($dependencies)) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: $execKernelDependencies must be an array with required keys [engine, loader].');
        }

        if (array_diff_key($dependencies, array_flip(['engine', 'loader', 'session_store', 'metrics_registry'])) !== []) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: unsupported dependency keys.');
        }

        $engine = $dependencies['engine'] ?? null;
        $loader = $dependencies['loader'] ?? null;
        $sessionStore = $dependencies['session_store'] ?? null;
        $metricsRegistry = $dependencies['metrics_registry'] ?? null;

        $this->validateRequiredKeys($dependencies, $engine, $loader);

        $this->validateTypes(
            $engine,
            $loader,
            $sessionStore,
            $metricsRegistry,
        );

        return [
            'engine' => $engine,
            'loader' => $loader,
            'session_store' => $sessionStore,
            'metrics_registry' => $metricsRegistry,
        ];
    }

    /**
     * @param array<string, mixed> $dependencies
     */
    private function validateRequiredKeys(array $dependencies, mixed $engine, mixed $loader): void
    {
        $missingKeys = [];

        if (!array_key_exists('engine', $dependencies) || $engine === null) {
            $missingKeys[] = 'engine';
        }

        if (!array_key_exists('loader', $dependencies) || $loader === null) {
            $missingKeys[] = 'loader';
        }

        if ($missingKeys !== []) {
            throw new RuntimeException(sprintf(
                'ExecKernel bootstrap misconfigured: missing required dependencies [%s]. Provide them in $execKernelDependencies before requiring src/Http/app.php.',
                implode(', ', $missingKeys),
            ));
        }
    }

    private function validateTypes(
        mixed $engine,
        mixed $loader,
        mixed $sessionStore,
        mixed $metricsRegistry,
    ): void {
        if (!$engine instanceof ExecKernel) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: dependency "engine" must be an instance of ExecKernel.');
        }

        if (!$loader instanceof GraphLoaderInterface) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: dependency "loader" must implement GraphLoaderInterface.');
        }

        if ($metricsRegistry !== null && !$metricsRegistry instanceof EndpointMetricsRegistry) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "metrics_registry" must be an EndpointMetricsRegistry.');
        }

        if ($sessionStore !== null && !$sessionStore instanceof SessionStoreInterface) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "session_store" must implement SessionStoreInterface.');
        }
    }
})->validate($execKernelDependencies);

$engine = $validatedDependencies['engine'];
$loader = $validatedDependencies['loader'];
$sessionStore = $validatedDependencies['session_store'];
$metricsRegistry = $validatedDependencies['metrics_registry'];

if ($sessionStore === null) {
    $sessionStore = new NullSessionStore();
}

return ExecKernelApi\Http\createApp(
    $engine,
    $loader,
    $sessionStore,
    $metricsRegistry,
);
