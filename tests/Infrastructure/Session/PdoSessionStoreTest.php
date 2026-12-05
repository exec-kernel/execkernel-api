<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Session;

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;
use PHPUnit\Framework\TestCase;

final class PdoSessionStoreTest extends TestCase
{
    private \PDO $connection;

    protected function setUp(): void
    {
        $this->connection = new \PDO('sqlite::memory:');
        $this->connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $schema = (file_get_contents(dirname(__DIR__, 3) . '/database/migrations/001_create_execkernel_sessions.sql') . file_get_contents(dirname(__DIR__, 3) . '/database/migrations/002_session_conditional_persistence.sql'));
        if ($schema === false || $schema === '') {
            throw new \RuntimeException('Missing session schema for tests.');
        }

        $this->connection->exec($schema);
    }

    public function testPersistAndLoadSessionSuccessfully(): void
    {
        $store = new PdoSessionStore($this->connection);
        $snapshot = new SessionSnapshot('session-ok', $this->makeState(1001, 11, 1700000000, 1700000050, 1700000050), 'es');

        $store->save($snapshot);
        $loaded = $store->load('session-ok');

        self::assertInstanceOf(SessionSnapshot::class, $loaded);
        self::assertSame('session-ok', $loaded->sessionId);
        self::assertSame(1001, $loaded->state->flowId);
        self::assertSame(11, $loaded->state->currentNodeId);
        self::assertSame(1700000000, $loaded->state->createdAt);
        self::assertSame(1700000050, $loaded->state->updatedAt);
        self::assertSame(1700000050, $loaded->state->lastTransitionAt);
        self::assertSame('es', $loaded->lang);
    }

    public function testLoadReturnsNullForMissingSession(): void
    {
        $store = new PdoSessionStore($this->connection);

        self::assertNull($store->load('missing-session'));
    }

    public function testExpiredSessionByTtlIsTreatedAsMissingAndDeletedOnLoad(): void
    {
        $store = new PdoSessionStore($this->connection, null, 10);
        $state = $this->makeState(2002, 9, time() - 100, time() - 20, time() - 25);

        $this->insertRow('session-expired-load', $state, 'es');

        self::assertNull($store->load('session-expired-load'));
        self::assertSame(0, $this->countRows('session-expired-load'));
    }

    public function testCorruptPayloadIsReportedAndPreserved(): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO execkernel_sessions
                (session_id, flow_id, current_node_id, payload_json, lang, created_at, updated_at, last_transition_at)
             VALUES
                (:session_id, :flow_id, :current_node_id, :payload_json, :lang, :created_at, :updated_at, :last_transition_at)',
        );

        $statement->execute([
            'session_id' => 'session-corrupt',
            'flow_id' => 3003,
            'current_node_id' => 7,
            'payload_json' => '{invalid-json',
            'lang' => 'es',
            'created_at' => time() - 60,
            'updated_at' => time() - 10,
            'last_transition_at' => time() - 10,
        ]);

        $store = new PdoSessionStore($this->connection, null, 60);

        try {
            $store->load('session-corrupt');
            self::fail('Expected corrupt state error.');
        } catch (\ExecKernel\Exception\InvalidSessionStateException) {}
        self::assertSame(1, $this->countRows('session-corrupt'));
    }

    public function testSaveUpdatesExistingSession(): void
    {
        $store = new PdoSessionStore($this->connection);

        $store->save(new SessionSnapshot('session-update', $this->makeState(4004, 1, 1710000000, 1710000010, 1710000010), 'es'));
        $store->save(new SessionSnapshot('session-update', $this->makeState(4004, 2, 1710000000, 1710000030, 1710000025), 'en'));

        $loaded = $store->load('session-update');

        self::assertInstanceOf(SessionSnapshot::class, $loaded);
        self::assertSame(2, $loaded->state->currentNodeId);
        self::assertSame(1710000030, $loaded->state->updatedAt);
        self::assertSame(1710000025, $loaded->state->lastTransitionAt);
        self::assertSame('en', $loaded->lang);
        self::assertSame(1, $this->countRows('session-update'));
    }

    public function testSaveDoesNotPersistAlreadyExpiredSnapshotWhenTtlIsConfigured(): void
    {
        $store = new PdoSessionStore($this->connection, null, 5);
        $expired = new SessionSnapshot('session-expired-save', $this->makeState(5005, 3, time() - 100, time() - 20, time() - 20), 'es');

        try {
            $store->save($expired);
            self::fail('Expired write must not acknowledge success.');
        } catch (\ExecKernel\Exception\SessionExpiredException) {}

        self::assertNull($store->load('session-expired-save'));
        self::assertSame(0, $this->countRows('session-expired-save'));
    }

    private function insertRow(string $sessionId, SessionState $state, string $lang): void
    {
        $serializer = new SessionStatePersistenceSerializer();
        $payloadJson = json_encode($serializer->serialize($state), JSON_THROW_ON_ERROR);

        $statement = $this->connection->prepare(
            'INSERT INTO execkernel_sessions
                (session_id, flow_id, current_node_id, payload_json, lang, created_at, updated_at, last_transition_at)
             VALUES
                (:session_id, :flow_id, :current_node_id, :payload_json, :lang, :created_at, :updated_at, :last_transition_at)',
        );

        $statement->execute([
            'session_id' => $sessionId,
            'flow_id' => $state->flowId,
            'current_node_id' => $state->currentNodeId,
            'payload_json' => $payloadJson,
            'lang' => $lang,
            'created_at' => $state->createdAt,
            'updated_at' => $state->updatedAt,
            'last_transition_at' => $state->lastTransitionAt,
        ]);
    }

    private function countRows(string $sessionId): int
    {
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM execkernel_sessions WHERE session_id = :session_id');
        $statement->execute(['session_id' => $sessionId]);

        return (int) $statement->fetchColumn();
    }

    private function makeState(
        int $flowId,
        int $nodeId,
        int $createdAt,
        int $updatedAt,
        int $lastTransitionAt,
    ): SessionState {
        return new SessionState(
            ('session-test-' . $flowId),
            $nodeId,
            new Context(['foo' => 'bar']),
            new History([], [$nodeId]),
            $createdAt,
            $updatedAt,
            $lastTransitionAt,
            null,
            null,
            flowId: $flowId,
        );
    }
}
