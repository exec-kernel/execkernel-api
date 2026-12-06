<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Routes;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use ExecKernelApi\Http\Controllers\ExecKernelController;
use ExecKernelApi\Http\Controllers\InternalMetricsController;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use Slim\App;

final class ExecKernelRoutes
{
    public static function register(
        App $app,
        ExecKernel $engine,
        GraphLoaderInterface $loader,
        SessionStoreInterface $sessionStore,
        ?EndpointMetricsRegistry $metricsRegistry = null,
    ): void {
        $sessionService = new ExecKernelSessionService($engine, $loader, $sessionStore);
        $controller = new ExecKernelController($sessionService);

        $app->group('/execkernel/session', function (\Slim\Routing\RouteCollectorProxy $group) use ($controller): void {
            $group->post('/start', [$controller, 'start']);
            $group->post('/next', [$controller, 'next']);
            $group->post('/resume', [$controller, 'resume']);
            $group->delete('/{session_id}', [$controller, 'destroy']);
        });

        $app->post('/execkernel/graph/inspect', [$controller, 'inspect']);
        $app->get('/execkernel/sessions/{session_id}/status', [$controller, 'status']);

        if ($metricsRegistry !== null) {
            $internalMetricsController = new InternalMetricsController($metricsRegistry);
            $app->get('/internal/metrics', [$internalMetricsController, 'index'])
                ->setName('execkernel.internal.metrics');
        }
    }
}
