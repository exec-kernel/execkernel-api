<?php

declare(strict_types=1);

namespace ExecKernelApi\Http\Observability;

final class EndpointMetricsRegistry
{
    /**
     * @var array<string, int>
     */
    private array $counts = [];

    /**
     * @var array<string, float>
     */
    private array $latencyTotals = [];

    /**
     * @var array<string, int>
     */
    private array $latencyCounts = [];

    /**
     * @var array<string, int>
     */
    private array $errorCounts = [];

    public function increment(string $method, string $endpoint, int $statusCode): void
    {
        $key = sprintf('%s %s %d', $method, $endpoint, $statusCode);
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
    }

    public function recordLatency(string $method, string $endpoint, int $statusCode, float $durationSeconds): void
    {
        $key = sprintf('%s %s %d', $method, $endpoint, $statusCode);
        $this->latencyTotals[$key] = ($this->latencyTotals[$key] ?? 0.0) + $durationSeconds;
        $this->latencyCounts[$key] = ($this->latencyCounts[$key] ?? 0) + 1;
    }

    public function incrementError(string $method, string $endpoint): void
    {
        $key = sprintf('%s %s', $method, $endpoint);
        $this->errorCounts[$key] = ($this->errorCounts[$key] ?? 0) + 1;
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /**
     * @return array<string, float>
     */
    public function latencyTotals(): array
    {
        return $this->latencyTotals;
    }

    /**
     * @return array<string, int>
     */
    public function latencyCounts(): array
    {
        return $this->latencyCounts;
    }

    /**
     * @return array<string, int>
     */
    public function errorCounts(): array
    {
        return $this->errorCounts;
    }

    public function reset(): void
    {
        $this->counts = [];
        $this->latencyTotals = [];
        $this->latencyCounts = [];
        $this->errorCounts = [];
    }
}
