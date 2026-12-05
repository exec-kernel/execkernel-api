<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Graph;

use ExecKernel\Domain\Graph\Graph;
use ExecKernel\Exception\FlowNotFoundException;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernel\Domain\Graph\GraphLoaderInterface;
use RuntimeException;

/**
 * Configured graph catalogue. A request selects an identifier, never a path.
 * JSON files are operator-provided and must remain stable for active sessions.
 */
final class GraphCatalogLoader implements GraphLoaderInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $byCode = [];
    /** @var array<int, string> */
    private array $byId = [];

    public function __construct(string $directory)
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            throw new RuntimeException('Graph catalogue directory is unavailable.');
        }
        foreach (glob(rtrim($directory, '/') . '/*.json') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('Graph catalogue requires regular JSON files.');
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Graph catalogue file is unreadable.');
            }
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            \ExecKernel\Infrastructure\Loader\GraphJsonRootGuard::assertUnique($contents);
            $code = is_array($payload) ? ($payload['graph_code'] ?? null) : null;
            $id = is_array($payload) ? ($payload['graph_id'] ?? null) : null;
            // Reserve numeric IDs for unambiguous persisted session lookup.
            if (!is_string($code) || !preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $code)
                || !is_int($id) || $id <= 0) {
                throw new RuntimeException('Graph catalogue entries require a valid code and positive numeric graph_id.');
            }
            if (isset($this->byCode[$code]) || isset($this->byId[$id])) {
                throw new RuntimeException('Duplicate graph catalogue identifier.');
            }
            $this->byCode[$code] = $payload;
            $this->byId[$id] = $code;
        }
        if ($this->byCode === []) {
            throw new RuntimeException('Graph catalogue is empty.');
        }
    }

    public function load(string|int $graphCode): Graph
    {
        $code = (string) $graphCode;
        if (ctype_digit($code)) {
            $code = (string) (int) $code === $code ? ($this->byId[(int) $code] ?? '') : '';
        }
        $payload = $this->byCode[$code] ?? null;
        if ($payload === null) {
            throw new FlowNotFoundException((string) $graphCode);
        }
        return (new ArrayGraphLoader($payload))->load($code);
    }

    public function validateAll(): void
    {
        foreach (array_keys($this->byCode) as $code) {
            $this->load($code);
        }
    }
}
