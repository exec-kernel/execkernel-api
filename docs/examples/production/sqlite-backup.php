<?php
// An operator example using PHP's SQLite3 backup API; this is not an ExecKernel CLI command.
declare(strict_types=1);

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php sqlite-backup.php SOURCE.sqlite NEW-SNAPSHOT.sqlite\n");
    exit(2);
}
[$script, $sourcePath, $snapshotPath] = $argv;
if (!str_starts_with($sourcePath, '/') || !is_file($sourcePath)
    || !str_starts_with($snapshotPath, '/') || !is_dir(dirname($snapshotPath))
    || file_exists($snapshotPath) || is_link($snapshotPath)) {
    fwrite(STDERR, "Use an existing absolute source and a new absolute destination.\n");
    exit(2);
}
umask(0077);
$source = null;
$snapshot = null;
try {
    $source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
    $source->enableExceptions(true);
    $source->busyTimeout(5000);
    $snapshot = new SQLite3($snapshotPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
    $snapshot->enableExceptions(true);
    $snapshot->busyTimeout(5000);
    if (!$source->backup($snapshot)) {
        throw new RuntimeException('SQLite backup did not complete.');
    }
    // The exported snapshot is closed and self-contained, with no pending WAL file.
    if (strtolower((string) $snapshot->querySingle('PRAGMA journal_mode = DELETE')) !== 'delete') {
        throw new RuntimeException('Could not finalize the snapshot journal mode.');
    }
    $check = $snapshot->query('PRAGMA integrity_check');
    $integrity = [];
    while ($row = $check->fetchArray(SQLITE3_NUM)) {
        $integrity[] = $row[0];
    }
    $check->finalize();
    if ($integrity !== ['ok']) {
        throw new RuntimeException('Snapshot integrity check failed.');
    }
    $sessions = (int) $snapshot->querySingle('SELECT COUNT(*) FROM execkernel_sessions');
    $migrations = (int) $snapshot->querySingle('SELECT COUNT(*) FROM schema_migrations');
    $snapshot->close();
    $snapshot = null;
    $source->close();
    $source = null;
    $hash = hash_file('sha256', $snapshotPath);
    if ($hash === false) {
        throw new RuntimeException('Could not hash the completed snapshot.');
    }
    echo json_encode(['integrity_check' => 'ok', 'sessions' => $sessions,
        'migrations' => $migrations, 'sha256' => $hash], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Backup failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    $snapshot?->close();
    $source?->close();
}
