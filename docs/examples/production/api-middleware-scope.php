<?php
// Run from the API project root after its Composer dependencies are available.
declare(strict_types=1);
require getcwd() . '/vendor/autoload.php';

use ExecKernelApi\Http\Middleware\ExecKernelRateLimitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

$request = (new ServerRequestFactory())->createServerRequest('POST', '/execkernel/session/resume')
    ->withBody((new StreamFactory())->createStream('{"session_id":"scope-example"}'));
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200);
    }
};
// A fixed clock isolates object lifetime from the passage of time.
$newLimiter = static fn () => new ExecKernelRateLimitMiddleware(
    new ResponseFactory(), maxRequests: 1, windowSeconds: 60, clock: static fn (): int => 100,
);
$limiter = $newLimiter();
$first = $limiter->process($request, $handler);
$second = $limiter->process($request, $handler);
$replacement = $newLimiter()->process($request, $handler);
echo json_encode([
    'same_object' => [$first->getStatusCode(), $second->getStatusCode()],
    'new_object' => $replacement->getStatusCode(),
    'limited_response' => json_decode((string) $second->getBody(), true, 512, JSON_THROW_ON_ERROR),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
