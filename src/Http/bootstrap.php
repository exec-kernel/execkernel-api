<?php

declare(strict_types=1);

namespace ExecKernelApi\Http;

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Http\Middleware\ExecKernelErrorHandler;
use ExecKernelApi\Http\Middleware\ExecKernelExceptionMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelLoggingMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelMetricsMiddleware;
use ExecKernelApi\Http\Middleware\ExecKernelRateLimitMiddleware;
use ExecKernelApi\Http\Middleware\TraceIdMiddleware;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use ExecKernelApi\Http\Routes\ExecKernelRoutes;
use ExecKernelApi\Infrastructure\Session\NullSessionStore;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Factory\AppFactory;

function createApp(
    ExecKernel $engine,
    GraphLoaderInterface $loader,
    ?SessionStoreInterface $sessionStore = null,
    ?EndpointMetricsRegistry $metricsRegistry = null,
    int $rateLimitRequests = 30,
    int $rateLimitWindowSeconds = 60,
    ?callable $shouldApplyRateLimit = null,
    ?array $rateLimitTargetEndpoints = null,
): App {
    $app = AppFactory::create();

    $sessionStore ??= new NullSessionStore();
    $metricsRegistry ??= new EndpointMetricsRegistry();

    if ($shouldApplyRateLimit === null && is_array($rateLimitTargetEndpoints) && $rateLimitTargetEndpoints !== []) {
        $shouldApplyRateLimit = static function (ServerRequestInterface $request) use ($rateLimitTargetEndpoints): bool {
            return in_array($request->getUri()->getPath(), $rateLimitTargetEndpoints, true);
        };
    }
    $app->add(new ExecKernelExceptionMiddleware($app->getResponseFactory()));
    $app->add(new ExecKernelRateLimitMiddleware(
        $app->getResponseFactory(),
        $rateLimitRequests,
        $rateLimitWindowSeconds,
        $shouldApplyRateLimit,
    ));
    $app->add(new ExecKernelLoggingMiddleware());
    $app->add(new ExecKernelMetricsMiddleware($metricsRegistry));
    $app->add(new TraceIdMiddleware());

    $errorMiddleware = $app->addErrorMiddleware(false, false, false);
    $errorMiddleware->setDefaultErrorHandler(
        new ExecKernelErrorHandler($app->getCallableResolver(), $app->getResponseFactory()),
    );

    ExecKernelRoutes::register($app, $engine, $loader, $sessionStore, $metricsRegistry);

    return $app;
}
