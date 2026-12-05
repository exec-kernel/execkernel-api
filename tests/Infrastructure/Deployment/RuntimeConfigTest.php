<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Deployment;

use ExecKernelApi\Infrastructure\Deployment\RuntimeConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RuntimeConfigTest extends TestCase
{
    public function testValidConfiguration(): void
    {
        $config = new RuntimeConfig('/tmp/sessions.sqlite', '/tmp/graphs', 86400, str_repeat('a', 64));
        self::assertSame(86400, $config->ttlSeconds);
        self::assertSame('/tmp/sessions.sqlite', $config->databasePath);
    }

    public function testWeakTokenIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new RuntimeConfig('/tmp/sessions.sqlite', '/tmp/graphs', 86400, 'demo');
    }

    public function testInvalidTtlIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        new RuntimeConfig('/tmp/sessions.sqlite', '/tmp/graphs', 0, str_repeat('a', 64));
    }
}
