<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Controllers;

use ExecKernelApi\Application\Dto\DeleteRequest;
use ExecKernelApi\Application\Dto\NextRequest;
use ExecKernelApi\Application\Dto\ResumeRequest;
use ExecKernelApi\Application\Dto\StartRequest;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpBadRequestException;
use ExecKernelApi\Http\JsonRequest;

final class ExecKernelController
{
    public function __construct(private readonly ExecKernelSessionService $sessionService)
    {
    }

    public function start(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = $this->parseJson($request);

        try {
            $dto = StartRequest::fromArray($payload);
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        $responseDto = $this->sessionService->start($dto);

        return $this->json($response, [
            ...$responseDto->toArray(),
        ]);
    }

    public function next(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = $this->parseJson($request);

        try {
            $dto = NextRequest::fromArray($payload);
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        $responseDto = $this->sessionService->next($dto);

        return $this->json($response, [
            ...$responseDto->toArray(),
        ]);
    }

    public function resume(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = $this->parseJson($request);

        try {
            $dto = ResumeRequest::fromArray($payload);
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        $responseDto = $this->sessionService->resume($dto);

        return $this->json($response, [
            ...$responseDto->toArray(),
        ]);
    }

    public function inspect(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = $this->parseJson($request);
        try {
            // Reuse the canonical flow identifier validation; do not start a session.
            $flow = StartRequest::fromArray(['flow' => $payload['flow'] ?? null])->flow;
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        return $this->json($response, $this->sessionService->inspect($flow));
    }

    public function status(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $dto = DeleteRequest::fromArray(['session_id' => $args['session_id'] ?? null]);
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        return $this->json($response, $this->sessionService->status($dto->sessionId));
    }

    public function destroy(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        try {
            $dto = DeleteRequest::fromArray([
                'session_id' => $args['session_id'] ?? null,
            ]);
        } catch (\InvalidArgumentException $exception) {
            throw new HttpBadRequestException($request, $exception->getMessage());
        }

        $responseDto = $this->sessionService->destroy($dto->sessionId);

        return $this->json($response, $responseDto->toArray());
    }

    private function json(ResponseInterface $response, array $payload, int $status = 200): ResponseInterface
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $response->getBody()->write($json);

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJson(ServerRequestInterface $request): array
    {
        $body = (string) $request->getBody();

        if (trim($body) === '') {
            throw new HttpBadRequestException($request, 'Invalid JSON payload');
        }

        try {
            return JsonRequest::decode($body);
        } catch (\JsonException) {
            throw new HttpBadRequestException($request, 'Invalid JSON payload');
        }
    }
}
