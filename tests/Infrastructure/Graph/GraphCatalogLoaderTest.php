<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Graph;

use ExecKernel\Exception\FlowNotFoundException;
use ExecKernelApi\Infrastructure\Graph\GraphCatalogLoader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GraphCatalogLoaderTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/execkernel-catalogue-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        copy(dirname(__DIR__, 3) . '/resources/graphs/demo.json', $this->directory . '/demo.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testCatalogueResolvesCodeAndPersistedNumericId(): void
    {
        $loader = new GraphCatalogLoader($this->directory);
        $loader->validateAll();
        self::assertSame(1001, $loader->load('demo-flow')->graphId);
        self::assertSame('demo-flow', $loader->load(1001)->graphCode);
    }

    public function testCatalogueRejectsRequestPathInsteadOfReadingFiles(): void
    {
        $loader = new GraphCatalogLoader($this->directory);
        $this->expectException(FlowNotFoundException::class);
        $loader->load($this->directory . '/demo.json');
    }

    public function testDuplicateGraphIdentifiersAreRejected(): void
    {
        copy($this->directory . '/demo.json', $this->directory . '/duplicate.json');
        $this->expectException(RuntimeException::class);
        new GraphCatalogLoader($this->directory);
    }

    public function testInvalidGraphIdentifierIsRejected(): void
    {
        file_put_contents($this->directory . '/invalid.json', '{"graph_code":"../escape","graph_id":1002}');
        $this->expectException(RuntimeException::class);
        new GraphCatalogLoader($this->directory);
    }
}
