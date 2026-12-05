<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Deployment;

use PDO;
use RuntimeException;

final class SqliteDatabase
{
    public static function connect(string $path): PDO
    {
        if ($path === '' || !str_starts_with($path, '/') || !is_dir(dirname($path))) {
            throw new RuntimeException('A persistent absolute SQLite path is required.');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }

    /** Apply immutable, ordered SQL migrations; fail on checksum drift. */
    public static function migrate(PDO $pdo, string $directory): void
    {
        $paths = glob(rtrim($directory, '/') . '/*.sql') ?: [];
        sort($paths, SORT_STRING);
        if ($paths === []) {
            throw new RuntimeException('No database migrations found.');
        }
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->beginTransaction();
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name TEXT PRIMARY KEY, sha256 TEXT NOT NULL)');
            $find = $pdo->prepare('SELECT sha256 FROM schema_migrations WHERE name = :name');
            $record = $pdo->prepare('INSERT INTO schema_migrations (name, sha256) VALUES (:name, :sha256)');
            foreach ($paths as $path) {
                $sql = file_get_contents($path);
                if ($sql === false) {
                    throw new RuntimeException('Cannot read database migration.');
                }
                $name = basename($path);
                $hash = hash('sha256', $sql);
                $find->execute(['name' => $name]);
                $applied = $find->fetchColumn();
                $find->closeCursor();
                if ($applied !== false) {
                    if ($applied !== $hash) {
                        throw new RuntimeException('Applied database migration checksum mismatch.');
                    }
                    continue;
                }
                $pdo->exec($sql);
                $record->execute(['name' => $name, 'sha256' => $hash]);
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public static function assertReady(PDO $pdo, ?string $migrationDirectory = null): void
    {
        $pdo->query('SELECT session_id, flow_id, current_node_id, payload_json, lang, created_at, updated_at, last_transition_at, write_version, signature FROM execkernel_sessions LIMIT 0');
        $ledger = $pdo->query('SELECT name, sha256 FROM schema_migrations')->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($migrationDirectory !== null) {
            $paths=glob(rtrim($migrationDirectory,'/').'/*.sql') ?: [];
            $expected=[];
            foreach($paths as $path) {
                $hash=hash_file('sha256',$path);
                if ($hash===false) throw new RuntimeException('Cannot read migration.');
                $expected[basename($path)]=$hash;
            }
            ksort($expected);ksort($ledger);
            if ($expected===[] || $expected!==$ledger) throw new RuntimeException('Database migration ledger is not ready.');
        }
    }
}
