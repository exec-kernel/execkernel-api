<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Middleware;

use ExecKernelApi\Application\Dto\ErrorDetails;
use ExecKernelApi\Http\Observability\RequestTrace;
use ExecKernelApi\Application\Dto\ErrorResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

final class DeploymentAccessMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly string $token)
    {
        if ($token === '') {
            throw new \InvalidArgumentException('A deployment token is required.');
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if ($path === '/healthz' && $request->getMethod() === 'GET') {
            return $handler->handle($request);
        }
        // Slim resolves percent-encoded paths. Apply the same decoding to
        // the internal-route exclusion before evaluating credentials.
        // The in-memory registry is not a cross-request collector under FPM.
        if (str_starts_with(rawurldecode($path), '/internal/')) {
            return $this->error($request, 404, 'EK-HTTP-404', 'Not Found');
        }
        $headers = $request->getHeader('Authorization');
        $authorization = count($headers) === 1 ? $headers[0] : '';
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]+)$/iD', $authorization, $matches)
            || !hash_equals($this->token, $matches[1])) {
            return $this->error($request, 401, 'EK-API-003', 'Unauthorized.')
                ->withHeader('WWW-Authenticate', 'Bearer realm="ExecKernel"');
        }
        return $handler->handle($request);
    }

    private function error(ServerRequestInterface $request, int $status, string $code, string $message): ResponseInterface
    {
        $trace = RequestTrace::resolve($request);
        $body = (new ErrorResponse(new ErrorDetails($code, $message, $status, $trace)))->toArray();
        $response = new Response($status);
        $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json')->withHeader('X-Trace-Id', $trace);
    }
}
