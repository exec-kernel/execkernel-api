<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Application\Dto;

use ExecKernelApi\Application\Dto\DeleteRequest;
use ExecKernelApi\Application\Dto\NextRequest;
use ExecKernelApi\Application\Dto\ResumeRequest;
use ExecKernelApi\Application\Dto\SessionResponse;
use ExecKernelApi\Application\Dto\StartRequest;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RequestDtoTest extends TestCase
{
    public function testStartRequestAcceptsValidPayload(): void
    {
        $dto = StartRequest::fromArray([
            'flow' => 'flow-code',
            'lang' => 'es',
            'context' => ['foo' => 'bar'],
        ]);

        self::assertSame('flow-code', $dto->flow);
        self::assertSame('es', $dto->lang);
        self::assertSame(['foo' => 'bar'], $dto->context);
    }

    public function testStartRequestRejectsInvalidFlow(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StartRequest::fromArray([
            'flow' => null,
        ]);
    }

    public function testStartRequestRejectsNonPositiveFlowId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StartRequest::fromArray([
            'flow' => 0,
        ]);
    }

    public function testStartRequestAcceptsNumericFlow(): void
    {
        $dto = StartRequest::fromArray([
            'flow' => 123,
            'lang' => 'es',
        ]);

        self::assertSame(123, $dto->flow);
        self::assertSame('es', $dto->lang);
    }

    /**
     * @dataProvider invalidFlowProvider
     */
    public function testStartRequestRejectsInvalidFlowTypes(mixed $flow): void
    {
        $this->expectException(InvalidArgumentException::class);

        StartRequest::fromArray([
            'flow' => $flow,
        ]);
    }

    public static function invalidFlowProvider(): array
    {
        return [
            'empty string' => [''],
            'array' => [['flow-code']],
            'negative int' => [-4],
        ];
    }

    public function testStartRequestRejectsEmptyLang(): void
    {
        $this->expectException(InvalidArgumentException::class);

        StartRequest::fromArray([
            'flow' => 'flow-code',
            'lang' => '  ',
        ]);
    }

    public function testStartRequestRejectsListContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object');

        StartRequest::fromArray([
            'flow' => 'flow-code',
            'context' => ['a', 'b'],
        ]);
    }

    public function testStartRequestRejectsEmptyListContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object');

        StartRequest::fromArray([
            'flow' => 'flow-code',
            'context' => [],
        ]);
    }

    public function testStartRequestRejectsContextWithNonStringKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object with string keys');

        StartRequest::fromArray([
            'flow' => 'flow-code',
            'context' => [1 => 'value', 'named' => 'value'],
        ]);
    }

    /**
     * @dataProvider unsupportedContextValuesProvider
     */
    public function testStartRequestRejectsContextWithUnsupportedValues(mixed $value): void
    {
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('context contains unsupported value');

            StartRequest::fromArray([
                'flow' => 'flow-code',
                'context' => ['bad' => $value],
            ]);
        } finally {
            if (is_resource($value)) {
                fclose($value);
            }
        }
    }

    public function testStartRequestAcceptsEmptyObjectContext(): void
    {
        $dto = StartRequest::fromArray([
            'flow' => 'flow-code',
            'context' => new \stdClass(),
        ]);

        self::assertSame([], $dto->context);
    }

    public function testNextRequestRejectsInvalidEdgeId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NextRequest::fromArray([
            'session_id' => 'session-123',
            'edge_id' => '3',
        ]);
    }

    public function testNextRequestAcceptsSignedIntegerEdgeIds(): void
    {
        foreach ([0, -5] as $id) {
            $dto = NextRequest::fromArray(['session_id'=>'session-123','edge_id'=>$id]);
            self::assertSame($id,$dto->edgeId);
        }
    }

    public function testNextRequestRejectsListContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object');

        NextRequest::fromArray([
            'session_id' => 'session-123',
            'edge_id' => 3,
            'context' => ['a', 'b'],
        ]);
    }

    public function testNextRequestRejectsEmptyListContext(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object');

        NextRequest::fromArray([
            'session_id' => 'session-123',
            'edge_id' => 3,
            'context' => [],
        ]);
    }

    public function testNextRequestRejectsContextWithNonStringKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('context must be an object with string keys');

        NextRequest::fromArray([
            'session_id' => 'session-123',
            'edge_id' => 3,
            'context' => [2 => 'value', 'named' => 'value'],
        ]);
    }

    /**
     * @dataProvider unsupportedContextValuesProvider
     */
    public function testNextRequestRejectsContextWithUnsupportedValues(mixed $value): void
    {
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('context contains unsupported value');

            NextRequest::fromArray([
                'session_id' => 'session-123',
                'edge_id' => 3,
                'context' => ['bad' => $value],
            ]);
        } finally {
            if (is_resource($value)) {
                fclose($value);
            }
        }
    }

    public function testNextRequestAcceptsEmptyObjectContext(): void
    {
        $dto = NextRequest::fromArray([
            'session_id' => 'session-123',
            'edge_id' => 3,
            'context' => new \stdClass(),
        ]);

        self::assertSame([], $dto->context);
    }

    public function testNextRequestRejectsBlankSessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        NextRequest::fromArray([
            'session_id' => '   ',
            'edge_id' => 3,
        ]);
    }

    public function testResumeRequestRejectsMissingSessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResumeRequest::fromArray([
            'session_id' => null,
        ]);
    }

    public function testResumeRequestRejectsBlankLang(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResumeRequest::fromArray([
            'session_id' => 'session-123',
            'lang' => ' ',
        ]);
    }

    public function testDeleteRequestAcceptsValidSessionId(): void
    {
        $dto = DeleteRequest::fromArray([
            'session_id' => ' session-123 ',
        ]);

        self::assertSame('session-123', $dto->sessionId);
    }

    public function testDeleteRequestRejectsEmptySessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('session_id must be a non-empty string');

        DeleteRequest::fromArray([
            'session_id' => '',
        ]);
    }

    public function testDeleteRequestRejectsNonStringSessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('session_id must be a non-empty string');

        DeleteRequest::fromArray([
            'session_id' => 123,
        ]);
    }

    public function testDeleteRequestRejectsWhitespaceSessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('session_id must be a non-empty string');

        DeleteRequest::fromArray([
            'session_id' => '   ',
        ]);
    }

    public static function unsupportedContextValuesProvider(): array
    {
        return [
            'datetime' => [new \DateTimeImmutable()],
            'null' => [null],
            'resource' => [fopen('php://memory', 'r')],
        ];
    }

    public function testSessionResponseSerializesPayload(): void
    {
        $response = new SessionResponse('session-123', ['state' => 'ok'], ['payload' => 'value']);

        self::assertSame([
            'session_id' => 'session-123',
            'state' => ['state' => 'ok'],
            'payload' => ['payload' => 'value'],
        ], $response->toArray());
    }
}
