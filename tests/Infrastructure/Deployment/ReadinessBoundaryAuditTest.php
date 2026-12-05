<?php
declare(strict_types=1);
namespace ExecKernelApi\Tests\Infrastructure\Deployment;

use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use PHPUnit\Framework\TestCase;

final class ReadinessBoundaryAuditTest extends TestCase
{
    public function testReadinessRejectsMissingOrDriftedMigrationLedger():void {
        $p=new \PDO('sqlite::memory:');
        $dir=dirname(__DIR__,3).'/database/migrations';
        SqliteDatabase::migrate($p,$dir);
        SqliteDatabase::assertReady($p,$dir);
        $p->exec("UPDATE schema_migrations SET sha256='wrong' WHERE name LIKE '001%'");
        $this->expectException(\RuntimeException::class);
        SqliteDatabase::assertReady($p,$dir);
    }
}
