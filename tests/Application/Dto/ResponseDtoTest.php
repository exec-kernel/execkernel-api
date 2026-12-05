<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Application\Dto;

use ExecKernelApi\Application\Dto\DeleteSessionResponse;
use ExecKernelApi\Application\Dto\ErrorDetails;
use ExecKernelApi\Application\Dto\ErrorResponse;
use ExecKernelApi\Application\Dto\SessionResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ResponseDtoTest extends TestCase
{
    public function testSessionResponseSerializesPayload(): void
    {
        $response = new SessionResponse('session-123', ['state' => 'ok'], ['payload' => 'value']);

        self::assertSame([
            'session_id' => 'session-123',
            'state' => ['state' => 'ok'],
            'payload' => ['payload' => 'value'],
        ], $response->toArray());
    }

    public function testSessionResponseDeserializesPayload(): void
    {
        $response = SessionResponse::fromArray([
            'session_id' => 'session-123',
            'state' => ['state' => 'ok'],
            'payload' => ['payload' => 'value'],
        ]);

        self::assertSame('session-123', $response->sessionId);
        self::assertSame(['state' => 'ok'], $response->state);
        self::assertSame(['payload' => 'value'], $response->payload);
    }

    public function testSessionResponseRejectsInvalidPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SessionResponse::fromArray([
            'session_id' => '',
            'state' => [],
            'payload' => [],
        ]);
    }

    public function testDeleteSessionResponseSerializesPayload(): void
    {
        $response = new DeleteSessionResponse(true, 'session-123');

        self::assertSame([
            'deleted' => true,
            'session_id' => 'session-123',
        ], $response->toArray());
    }

    public function testDeleteSessionResponseDeserializesPayload(): void
    {
        $response = DeleteSessionResponse::fromArray([
            'deleted' => true,
            'session_id' => 'session-123',
        ]);

        self::assertTrue($response->deleted);
        self::assertSame('session-123', $response->sessionId);
    }

    public function testDeleteSessionResponseAllowsNullSessionId(): void
    {
        $response = DeleteSessionResponse::fromArray([
            'deleted' => true,
            'session_id' => null,
        ]);

        self::assertNull($response->sessionId);
    }

    public function testErrorResponseSerializesPayload(): void
    {
        $error = new ErrorDetails('EK-INPUT-400', 'Invalid', 400, 'trace-123');
        $response = new ErrorResponse($error);

        self::assertSame([
            'error' => [
                'code' => 'EK-INPUT-400',
                'message' => 'Invalid',
                'details' => [
                    'http' => 400,
                    'trace_id' => 'trace-123',
                ],
            ],
        ], $response->toArray());
    }

    public function testErrorResponseDeserializesPayload(): void
    {
        $response = ErrorResponse::fromArray([
            'error' => [
                'code' => 'EK-INPUT-400',
                'message' => 'Invalid',
                'details' => [
                    'http' => 400,
                    'trace_id' => 'trace-123',
                ],
            ],
        ]);

        self::assertSame('EK-INPUT-400', $response->error->code);
        self::assertSame('Invalid', $response->error->message);
        self::assertSame(400, $response->error->http);
        self::assertSame('trace-123', $response->error->traceId);
    }

    public function testErrorResponseRejectsInvalidPayload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ErrorResponse::fromArray([
            'error' => 'not-array',
        ]);
    }
}
