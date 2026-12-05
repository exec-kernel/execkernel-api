<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Session;

use ExecKernel\Domain\Session\SessionBoundIntegrityInterface;
use ExecKernel\Exception\DependencyFailureException;
use ExecKernel\Exception\InvalidSessionStateException;
use ExecKernel\Exception\SessionIntegrityException;
use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use ExecKernelApi\Application\Ports\ConditionalSessionStoreInterface;
use ExecKernelApi\Application\Session\SessionSnapshot;
use PDO;

/** SQLite adapter. All mutating acknowledgements follow a committed, checked transaction. */
final class PdoSessionStore implements ConditionalSessionStoreInterface
{
    private readonly SessionStatePersistenceSerializer $serializer;
    private readonly \Closure $clock;

    public function __construct(
        private readonly PDO $connection,
        ?SessionStatePersistenceSerializer $serializer = null,
        private readonly ?int $ttlSeconds = null,
        ?callable $timeProvider = null,
        private readonly ?SessionBoundIntegrityInterface $integrity = null,
    ) {
        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new \InvalidArgumentException('Conditional PDO persistence requires SQLite.');
        }
        if ($ttlSeconds !== null && $ttlSeconds < 1) throw new \InvalidArgumentException('Session TTL must be positive.');
        $this->serializer = $serializer ?? new SessionStatePersistenceSerializer();
        $this->clock = $timeProvider === null ? static fn():int => time() : \Closure::fromCallable($timeProvider);
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function save(SessionSnapshot $snapshot): void
    {
        // Legacy direct upsert, never used for API start/next on this adapter.
        $this->transaction(function () use ($snapshot): void {
            $old = $this->read($snapshot->sessionId);
            $this->write($snapshot, $old !== null);
        });
    }

    public function createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot
    {
        return $this->transaction(function () use ($snapshot): SessionSnapshot {
            $old = $this->read($snapshot->sessionId);
            $now = ($this->clock)();
            SessionExpiry::assertWritable($snapshot->state, $this->ttlSeconds, $now);
            if ($old !== null) {
                if (!SessionExpiry::expired($old->state, $this->ttlSeconds, $now)) {
                    throw new SessionPersistenceConflictException($snapshot->sessionId);
                }
                $this->remove($snapshot->sessionId);
            }
            return $this->write($snapshot, false);
        });
    }

    public function saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot
    {
        return $this->transaction(function () use ($expected, $snapshot): SessionSnapshot {
            $old = $this->read($snapshot->sessionId);
            if ($expected->sessionId !== $snapshot->sessionId || $old === null
                || $expected->writeVersion === null || $expected->writeVersion !== $old->writeVersion
                || !$expected->sameContent($old)
                || SessionExpiry::expired($old->state, $this->ttlSeconds, ($this->clock)())) {
                throw new SessionPersistenceConflictException($snapshot->sessionId);
            }
            return $this->write($snapshot, true);
        });
    }

    public function load(string $sessionId): ?SessionSnapshot
    {
        $snapshot = $this->read($sessionId);
        if ($snapshot === null || !SessionExpiry::expired($snapshot->state, $this->ttlSeconds, ($this->clock)())) {
            return $snapshot;
        }
        // Re-read under the same writer lock: never delete a newer refresh.
        return $this->transaction(function () use ($sessionId): ?SessionSnapshot {
            $current = $this->read($sessionId);
            if ($current !== null && SessionExpiry::expired($current->state, $this->ttlSeconds, ($this->clock)())) {
                $this->remove($sessionId);
                return null;
            }
            return $current;
        });
    }

    public function delete(string $sessionId): void
    {
        $this->transaction(fn() => $this->remove($sessionId));
    }

    private function read(string $id): ?SessionSnapshot
    {
        $stmt = $this->connection->prepare('SELECT * FROM execkernel_sessions WHERE session_id = :id');
        $stmt->execute(['id'=>$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($row === false) return null;
        $record = SessionRecord::fromRow($row, $this->serializer);
        if ($record->sessionId !== $id) throw new InvalidSessionStateException(['reason'=>'session_identity_mismatch']);
        $snapshot = $record->toSessionSnapshot($this->serializer);
        if ($this->integrity !== null) {
            if ($record->signature === null || !$this->integrity->verifyForSession($id, $snapshot->state, $record->signature)) {
                throw new SessionIntegrityException('signature_invalid_or_missing');
            }
        } elseif ($record->signature !== null) {
            throw new SessionIntegrityException('signature_verifier_missing');
        }
        return $snapshot;
    }

    private function write(SessionSnapshot $snapshot, bool $exists): SessionSnapshot
    {
        SessionExpiry::assertWritable($snapshot->state, $this->ttlSeconds, ($this->clock)());
        $version = bin2hex(random_bytes(16));
        $signature = $this->integrity?->signForSession($snapshot->sessionId, $snapshot->state);
        if ($this->integrity !== null && ($signature === null || $signature === '')) {
            throw new SessionIntegrityException('signature_missing');
        }
        $record = SessionRecord::fromSnapshot($snapshot, $this->serializer, $version, $signature);
        $data = [
            'session_id'=>$record->sessionId, 'flow_id'=>$record->flowId, 'current_node_id'=>$record->currentNodeId,
            'payload_json'=>$this->serializer->encode($record->payload), 'lang'=>$record->lang,
            'created_at'=>$record->createdAt, 'updated_at'=>$record->updatedAt,
            'last_transition_at'=>$record->lastTransitionAt, 'write_version'=>$version, 'signature'=>$signature,
        ];
        $columns = array_keys($data);
        if ($exists) {
            $updates = array_map(static fn(string $column):string => $column.' = :'.$column, array_slice($columns,1));
            $sql = 'UPDATE execkernel_sessions SET '.implode(', ',$updates).' WHERE session_id = :session_id';
        } else {
            $sql = 'INSERT INTO execkernel_sessions ('.implode(', ',$columns).') VALUES (:'.implode(', :',$columns).')';
        }
        $stmt = $this->connection->prepare($sql);
        foreach ($data as $field=>$value) {
            $stmt->bindValue(':'.$field,$value,$value===null?PDO::PARAM_NULL:(is_int($value)?PDO::PARAM_INT:PDO::PARAM_STR));
        }
        $stmt->execute();
        if ($stmt->rowCount() !== 1) throw new DependencyFailureException(['reason'=>'session_write_unconfirmed']);
        $restored = $this->read($snapshot->sessionId);
        if ($restored === null || $restored->writeVersion !== $version || !$restored->sameContent($snapshot)) {
            throw new DependencyFailureException(['reason'=>'session_write_unconfirmed']);
        }
        // Compare the actual serialized bytes, including metadata and optional seal.
        $check = $this->connection->prepare('SELECT payload_json, signature FROM execkernel_sessions WHERE session_id = :id');
        $check->execute(['id'=>$snapshot->sessionId]);
        $actual=$check->fetch(PDO::FETCH_ASSOC);$check->closeCursor();
        if ($actual === false || $actual['payload_json'] !== $data['payload_json'] || $actual['signature'] !== $signature) {
            throw new DependencyFailureException(['reason'=>'session_write_unconfirmed']);
        }
        return $restored;
    }

    private function remove(string $id): void
    {
        $stmt=$this->connection->prepare('DELETE FROM execkernel_sessions WHERE session_id = :id');
        $stmt->execute(['id'=>$id]);
        $check=$this->connection->prepare('SELECT 1 FROM execkernel_sessions WHERE session_id = :id');
        $check->execute(['id'=>$id]);$exists=$check->fetchColumn();$check->closeCursor();
        if ($exists !== false) throw new DependencyFailureException(['reason'=>'session_delete_unconfirmed']);
    }

    private function transaction(callable $operation): mixed
    {
        if ($this->connection->inTransaction()) {
            throw new DependencyFailureException(['reason'=>'external_session_transaction']);
        }
        // BEGIN IMMEDIATE serializes writers across independent connections.
        // No success is reported before COMMIT; do not retry an ambiguous commit.
        $this->connection->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $this->connection->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            try { $this->connection->exec('ROLLBACK'); } catch (\Throwable) {}
            throw $error;
        }
    }
}
