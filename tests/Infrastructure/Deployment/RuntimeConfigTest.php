<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Deployment;

use ExecKernelApi\Infrastructure\Deployment\RuntimeConfig;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private const BUDGET_ENV = [
        'EXECKERNEL_CUSTOM_RULE_MAX_MS',
        'EXECKERNEL_RULE_MAX_MS',
        'EXECKERNEL_NAVIGATION_MAX_MS',
        'EXECKERNEL_OPERATION_MAX_MS',
    ];

    private function withBudgetEnvironment(array $values, callable $test): void
    {
        $token = tempnam(sys_get_temp_dir(), 'ek-test-token-');
        file_put_contents($token, str_repeat('a', 64));
        $values['EXECKERNEL_API_TOKEN_FILE'] = $token;
        $values['EXECKERNEL_SESSION_TTL_SECONDS'] = '86400';
        $original = [];
        try {
            foreach ($values as $key => $value) {
                $original[$key] = getenv($key);
                putenv($value === null ? $key : "$key=$value");
            }
            $test();
        } finally {
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : "$key=$value");
            }
            unlink($token);
        }
    }

    public function testMissingOrEmptyBudgetsAreDisabled(): void
    {
        $this->withBudgetEnvironment(array_combine(self::BUDGET_ENV, [null, '', null, '']), function (): void {
            $budget = RuntimeConfig::fromEnvironment()->performanceBudget;
            self::assertSame([null, null, null, null], [
                $budget->customRuleMaxMs, $budget->ruleMaxMs, $budget->navigationMaxMs, $budget->operationMaxMs,
            ]);
        });
    }

    public function testEnvironmentConfiguresAllRuntimeBudgets(): void
    {
        $this->withBudgetEnvironment(array_combine(self::BUDGET_ENV, ['125.5', '250', '500', '1000']), function (): void {
            $budget = RuntimeConfig::fromEnvironment()->performanceBudget;
            self::assertSame([125.5, 250.0, 500.0, 1000.0], [
                $budget->customRuleMaxMs, $budget->ruleMaxMs, $budget->navigationMaxMs, $budget->operationMaxMs,
            ]);
        });
    }

    public static function invalidBudgets(): iterable
    {
        foreach (self::BUDGET_ENV as $name) {
            foreach (['0', '-1', 'NaN', '1e999', 'invalid'] as $value) {
                yield [$name, $value];
            }
        }
    }

    #[DataProvider('invalidBudgets')]
    public function testInvalidEnvironmentBudgetRejected(string $name, string $value): void
    {
        $this->withBudgetEnvironment([$name => $value] + array_fill_keys(self::BUDGET_ENV, null), function () use ($name): void {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($name);
            RuntimeConfig::fromEnvironment();
        });
    }
}
