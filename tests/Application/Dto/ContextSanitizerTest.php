<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Application\Dto;

use ExecKernelApi\Application\Dto\ContextSanitizer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContextSanitizerTest extends TestCase
{
    public function testSanitizeReturnsNullWhenContextIsNull(): void
    {
        self::assertNull(ContextSanitizer::sanitize(null));
    }

    public function testSanitizeAcceptsEmptyObjectContext(): void
    {
        self::assertSame([], ContextSanitizer::sanitize(new \stdClass()));
    }

    /**
     * @dataProvider invalidContextProvider
     */
    public function testSanitizeRejectsInvalidContexts(mixed $context, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        ContextSanitizer::sanitize($context);
    }

    /**
     * @dataProvider validContextProvider
     */
    public function testSanitizeAcceptsValidContexts(mixed $context, array $expected): void
    {
        self::assertSame($expected, ContextSanitizer::sanitize($context));
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function invalidContextProvider(): array
    {
        return [
            'root list from array' => [
                ['a', 'b'],
                'context must be an object',
            ],
            'root scalar string' => [
                'invalid',
                'context must be an object',
            ],
            'root scalar number' => [
                42,
                'context must be an object',
            ],
            'root scalar bool' => [
                true,
                'context must be an object',
            ],
            'root list from object with numeric key' => [
                (object) ['0' => 'value'],
                'context must be an object with string keys',
            ],
            'nested list' => [
                (object) ['items' => ['a', 'b']],
                'context must not contain lists',
            ],
            'nested object' => [
                (object) ['meta' => (object) ['nested' => 'value']],
                'context must not contain nested objects',
            ],
            'non-string key' => [
                [1 => 'value', 'named' => 'value'],
                'context must be an object with string keys',
            ],
            'null value' => [
                ['meta' => null],
                'context contains unsupported value',
            ],
            'unsupported object value' => [
                ['bad' => new \DateTimeImmutable()],
                'context contains unsupported value',
            ],
        ];
    }

    /**
     * @return array<string, array{0: mixed, 1: array<string, scalar>}>
     */
    public static function validContextProvider(): array
    {
        return [
            'array with scalar values' => [
                [
                    'age' => 30,
                    'flag' => true,
                    'text' => 'ok',
                    'ratio' => 1.5,
                    'score' => -10,
                ],
                [
                    'age' => 30,
                    'flag' => true,
                    'text' => 'ok',
                    'ratio' => 1.5,
                    'score' => -10,
                ],
            ],
            'object with scalar values' => [
                (object) [
                    'age' => 30,
                    'flag' => true,
                    'text' => 'ok',
                    'ratio' => 1.5,
                ],
                [
                    'age' => 30,
                    'flag' => true,
                    'text' => 'ok',
                    'ratio' => 1.5,
                ],
            ],
        ];
    }
}
