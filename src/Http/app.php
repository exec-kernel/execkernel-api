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
     * @return array{engine: ExecKernel, loader: GraphLoaderInterface, session_store: ?SessionStoreInterface, metrics_registry: ?EndpointMetricsRegistry, rate_limit_requests: int, rate_limit_window_seconds: int, rate_limit_target_endpoints: ?array}
     */
    public function validate(mixed $dependencies): array
    {
        if (!is_array($dependencies)) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: $execKernelDependencies must be an array with required keys [engine, loader].');
        }

        $engine = $dependencies['engine'] ?? null;
        $loader = $dependencies['loader'] ?? null;
        $sessionStore = $dependencies['session_store'] ?? null;
        $metricsRegistry = $dependencies['metrics_registry'] ?? null;

        $this->validateRequiredKeys($dependencies, $engine, $loader);
        $rateLimitRequests = $dependencies['rateLimitRequests'] ?? 30;
        $rateLimitWindowSeconds = $dependencies['rateLimitWindowSeconds'] ?? 60;
        $rateLimitTargetEndpoints = $dependencies['rateLimitTargetEndpoints'] ?? null;

        $this->validateTypes(
            $engine,
            $loader,
            $sessionStore,
            $metricsRegistry,
            $rateLimitRequests,
            $rateLimitWindowSeconds,
            $rateLimitTargetEndpoints,
        );

        return [
            'engine' => $engine,
            'loader' => $loader,
            'session_store' => $sessionStore,
            'metrics_registry' => $metricsRegistry,
            'rate_limit_requests' => $rateLimitRequests,
            'rate_limit_window_seconds' => $rateLimitWindowSeconds,
            'rate_limit_target_endpoints' => $rateLimitTargetEndpoints,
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
        mixed $rateLimitRequests,
        mixed $rateLimitWindowSeconds,
        mixed $rateLimitTargetEndpoints,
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

        if (!is_int($rateLimitRequests) || $rateLimitRequests <= 0) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "rateLimitRequests" must be a positive integer.');
        }

        if (!is_int($rateLimitWindowSeconds) || $rateLimitWindowSeconds <= 0) {
            throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "rateLimitWindowSeconds" must be a positive integer.');
        }

        if ($rateLimitTargetEndpoints !== null) {
            if (!is_array($rateLimitTargetEndpoints)) {
                throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "rateLimitTargetEndpoints" must be an array of non-empty strings.');
            }

            foreach ($rateLimitTargetEndpoints as $endpoint) {
                if (!is_string($endpoint) || trim($endpoint) === '') {
                    throw new RuntimeException('ExecKernel bootstrap misconfigured: optional dependency "rateLimitTargetEndpoints" must be an array of non-empty strings.');
                }
            }
        }
    }
})->validate($execKernelDependencies);

$engine = $validatedDependencies['engine'];
$loader = $validatedDependencies['loader'];
$sessionStore = $validatedDependencies['session_store'];
$metricsRegistry = $validatedDependencies['metrics_registry'];
$rateLimitRequests = $validatedDependencies['rate_limit_requests'];
$rateLimitWindowSeconds = $validatedDependencies['rate_limit_window_seconds'];
$rateLimitTargetEndpoints = $validatedDependencies['rate_limit_target_endpoints'];

if ($sessionStore === null) {
    $sessionStore = new NullSessionStore();
}

return ExecKernelApi\Http\createApp(
    $engine,
    $loader,
    $sessionStore,
    $metricsRegistry,
    $rateLimitRequests,
    $rateLimitWindowSeconds,
    null,
    $rateLimitTargetEndpoints,
);
