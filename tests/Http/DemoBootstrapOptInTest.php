<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DemoBootstrapOptInTest extends TestCase
{
    public static function disabledValues(): iterable
    {
        yield 'unset' => [null];
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'ambiguous' => ['true'];
        yield 'invalid' => ['01'];
    }

    #[DataProvider('disabledValues')]
    public function testBootstrapRequiresExactOptInEvenWithWebDemoEnabled(?string $value): void
    {
        $previousBootstrap = getenv('EXECKERNEL_DEMO_BOOTSTRAP');
        $previousUi = getenv('EXECKERNEL_DEMO_UI');
        putenv('EXECKERNEL_DEMO_UI=1');
        putenv($value === null ? 'EXECKERNEL_DEMO_BOOTSTRAP' : 'EXECKERNEL_DEMO_BOOTSTRAP=' . $value);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('In-memory demo bootstrap is disabled.');
            require __DIR__ . '/../../src/Http/app_demo.php';
        } finally {
            putenv($previousBootstrap === false ? 'EXECKERNEL_DEMO_BOOTSTRAP' : 'EXECKERNEL_DEMO_BOOTSTRAP=' . $previousBootstrap);
            putenv($previousUi === false ? 'EXECKERNEL_DEMO_UI' : 'EXECKERNEL_DEMO_UI=' . $previousUi);
        }
    }

    #[DataProvider('disabledValues')]
    public function testDisabledPublicEntryPointReturnsNotFound(?string $value): void
    {
        // The separate PHP process permits headers and isolates the example
        // from the Composer/runtime state of the PHPUnit process.
        $path = dirname(__DIR__, 2) . '/public/index.php';
        $script = <<<'PHP'
putenv('EXECKERNEL_DEMO_UI=1');
putenv($argv[2] === 'unset' ? 'EXECKERNEL_DEMO_BOOTSTRAP' : 'EXECKERNEL_DEMO_BOOTSTRAP=' . $argv[2]);
ob_start();
require $argv[1];
$body = ob_get_clean();
echo json_encode(['status' => http_response_code(), 'body' => $body, 'loaded' => class_exists('Slim\App', false)], JSON_THROW_ON_ERROR);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, $path, $value ?? 'unset'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);
        self::assertSame('', $err);
        self::assertSame(['status' => 404, 'body' => "Not Found\n", 'loaded' => false], json_decode($out, true, 512, JSON_THROW_ON_ERROR));
    }
}
