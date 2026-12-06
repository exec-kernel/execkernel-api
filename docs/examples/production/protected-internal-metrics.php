<?php
// Example for a custom, long-lived Slim host. Load the API bootstrap first.
declare(strict_types=1);

use ExecKernel\Domain\Engine\ExecKernel;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use ExecKernelApi\Application\Ports\SessionStoreInterface;
use ExecKernelApi\Http\Observability\EndpointMetricsRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use function ExecKernelApi\Http\createApp;

return static function (
    ExecKernel $engine,
    GraphLoaderInterface $loader,
    SessionStoreInterface $store,
    string $metricsToken,
): App {
    // Supply a separate random secret from your own configuration or secret manager.
    if (preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $metricsToken) !== 1) {
        throw new InvalidArgumentException('A valid metrics token is required.');
    }

    $app = createApp($engine, $loader, $store, metricsRegistry: new EndpointMetricsRegistry());

    $responseFactory = $app->getResponseFactory();

    // Attach protection to the actual registered route, not a raw URI comparison.
    $app->getRouteCollector()->getNamedRoute('execkernel.internal.metrics')->add(
        static function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($responseFactory, $metricsToken): ResponseInterface {
            $headers = $request->getHeader('Authorization');
            if (count($headers) !== 1
                || preg_match('/^Bearer ([A-Za-z0-9_-]+)$/iD', $headers[0], $matches) !== 1
                || !hash_equals($metricsToken, $matches[1])) {
                return $responseFactory->createResponse(401)
                    ->withHeader('WWW-Authenticate', 'Bearer realm="ExecKernel metrics"')
                    ->withHeader('Cache-Control', 'no-store');
            }

            return $handler->handle($request);
        },
    );

    return $app;
};
