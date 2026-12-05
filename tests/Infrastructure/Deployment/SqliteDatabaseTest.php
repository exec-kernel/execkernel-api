<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Deployment;

use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SqliteDatabaseTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/execkernel-db-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        mkdir($this->directory . '/migrations', 0700);
        copy(
            dirname(__DIR__, 3) . '/database/migrations/001_create_execkernel_sessions.sql',
            $this->directory . '/migrations/001_create_execkernel_sessions.sql',
        );
        copy(
            dirname(__DIR__, 3) . '/database/migrations/002_session_conditional_persistence.sql',
            $this->directory . '/migrations/002_session_conditional_persistence.sql',
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/migrations/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory . '/migrations');
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testMigrationsAreRepeatableAndPersistent(): void
    {
        $path = $this->directory . '/sessions.sqlite';
        $pdo = SqliteDatabase::connect($path);
        SqliteDatabase::migrate($pdo, $this->directory . '/migrations');
        SqliteDatabase::assertReady($pdo);
        $pdo = null;
        $pdo = SqliteDatabase::connect($path);
        SqliteDatabase::migrate($pdo, $this->directory . '/migrations');
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
        self::assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
    }

    public function testChangedAppliedMigrationFailsWithoutChangingDatabase(): void
    {
        $pdo = SqliteDatabase::connect($this->directory . '/sessions.sqlite');
        SqliteDatabase::migrate($pdo, $this->directory . '/migrations');
        file_put_contents($this->directory . '/migrations/001_create_execkernel_sessions.sql', "\n-- changed\n", FILE_APPEND);
        try {
            SqliteDatabase::migrate($pdo, $this->directory . '/migrations');
            self::fail('Expected migration checksum mismatch.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('checksum mismatch', $error->getMessage());
        }
        self::assertFalse($pdo->inTransaction());
        SqliteDatabase::assertReady($pdo);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn());
    }

    public function testMigrationFailureRollsBackTransaction(): void
    {
        file_put_contents($this->directory . '/migrations/003_invalid.sql', 'THIS IS NOT SQL;');
        $pdo = SqliteDatabase::connect($this->directory . '/sessions.sqlite');
        try {
            SqliteDatabase::migrate($pdo, $this->directory . '/migrations');
            self::fail('Expected SQL failure.');
        } catch (\PDOException) {
            self::assertFalse($pdo->inTransaction());
        }
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='execkernel_sessions'")->fetchColumn());
    }
}
