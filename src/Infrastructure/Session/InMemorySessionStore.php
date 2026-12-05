<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Session;

use ExecKernel\Exception\SessionPersistenceConflictException;
use ExecKernelApi\Application\Ports\ConditionalSessionStoreInterface;
use ExecKernelApi\Application\Session\SessionSnapshot;

final class InMemorySessionStore implements ConditionalSessionStoreInterface
{
    /** @var array<string, SessionSnapshot> */
    private array $sessions = [];
    private readonly \Closure $timeProvider;

    public function __construct(
        array $sessions = [],
        private readonly ?int $ttlSeconds = null,
        ?callable $timeProvider = null,
    ) {
        if ($ttlSeconds !== null && $ttlSeconds < 1) throw new \InvalidArgumentException('Session TTL must be positive.');
        $this->timeProvider = $timeProvider ? \Closure::fromCallable($timeProvider) : static fn():int => time();
        foreach ($sessions as $id=>$snapshot) {
            if (!$snapshot instanceof SessionSnapshot || (string)$id !== $snapshot->sessionId) {
                throw new \InvalidArgumentException('Invalid seeded session.');
            }
            $this->sessions[$id] = $snapshot->withWriteVersion(bin2hex(random_bytes(16)));
        }
    }

    public function save(SessionSnapshot $snapshot): void
    {
        $this->write($snapshot);
    }

    public function createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot
    {
        SessionExpiry::assertWritable($snapshot->state, $this->ttlSeconds, ($this->timeProvider)());
        if ($this->load($snapshot->sessionId) !== null) throw new SessionPersistenceConflictException($snapshot->sessionId);
        return $this->write($snapshot);
    }

    public function saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot
    {
        $old = $this->load($snapshot->sessionId);
        if ($expected->sessionId !== $snapshot->sessionId || $old === null || $expected->writeVersion === null
            || $expected->writeVersion !== $old->writeVersion || !$expected->sameContent($old)) {
            throw new SessionPersistenceConflictException($snapshot->sessionId);
        }
        return $this->write($snapshot);
    }

    public function load(string $sessionId): ?SessionSnapshot
    {
        $snapshot = $this->sessions[$sessionId] ?? null;
        if ($snapshot !== null && SessionExpiry::expired($snapshot->state, $this->ttlSeconds, ($this->timeProvider)())) {
            unset($this->sessions[$sessionId]);
            return null;
        }
        return $snapshot;
    }

    public function delete(string $sessionId): void
    {
        unset($this->sessions[$sessionId]);
    }

    private function write(SessionSnapshot $snapshot): SessionSnapshot
    {
        SessionExpiry::assertWritable($snapshot->state, $this->ttlSeconds, ($this->timeProvider)());
        return $this->sessions[$snapshot->sessionId] = $snapshot->withWriteVersion(bin2hex(random_bytes(16)));
    }
}
