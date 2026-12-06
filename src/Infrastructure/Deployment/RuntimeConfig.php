<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Deployment;

use RuntimeException;
use ExecKernel\Domain\Engine\PerformanceBudget;

final class RuntimeConfig
{
    public function __construct(
        public readonly string $databasePath,
        public readonly string $graphDirectory,
        public readonly int $ttlSeconds,
        public readonly string $apiToken,
        public readonly PerformanceBudget $performanceBudget = new PerformanceBudget(),
    ) {
        if (!preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $apiToken)) {
            throw new RuntimeException('A valid deployment API token is required.');
        }
        if ($ttlSeconds < 1) {
            throw new RuntimeException('Session TTL must be positive.');
        }
    }

    public static function fromEnvironment(): self
    {
        $file = getenv('EXECKERNEL_API_TOKEN_FILE') ?: '/run/secrets/api_token';
        $token = is_readable($file) ? file_get_contents($file) : false;
        if ($token === false) {
            throw new RuntimeException('Deployment API token is unavailable.');
        }
        $ttl = getenv('EXECKERNEL_SESSION_TTL_SECONDS');
        $ttl = $ttl === false ? '86400' : $ttl;
        $seconds = filter_var($ttl, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($seconds === false) {
            throw new RuntimeException('Invalid session TTL.');
        }
        return new self(
            getenv('EXECKERNEL_SQLITE_PATH') ?: '/var/lib/execkernel/sessions.sqlite',
            getenv('EXECKERNEL_GRAPH_DIR') ?: '/app/resources/graphs',
            $seconds,
            trim($token),
            new PerformanceBudget(
                customRuleMaxMs: self::optionalBudget('EXECKERNEL_CUSTOM_RULE_MAX_MS'),
                ruleMaxMs: self::optionalBudget('EXECKERNEL_RULE_MAX_MS'),
                navigationMaxMs: self::optionalBudget('EXECKERNEL_NAVIGATION_MAX_MS'),
                operationMaxMs: self::optionalBudget('EXECKERNEL_OPERATION_MAX_MS'),
            ),
        );
    }

    private static function optionalBudget(string $name): ?float
    {
        $raw = getenv($name);
        if ($raw === false || $raw === '') {
            return null;
        }
        if (!is_numeric($raw) || !is_finite((float) $raw) || (float) $raw <= 0.0) {
            throw new RuntimeException('Invalid execution budget: ' . $name);
        }
        return (float) $raw;
    }
}
