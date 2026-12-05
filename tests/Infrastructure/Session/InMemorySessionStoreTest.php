<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Session;

use ExecKernel\Domain\Session\Context;
use ExecKernel\Domain\Session\History;
use ExecKernel\Domain\Session\SessionState;
use ExecKernelApi\Application\Session\SessionSnapshot;
use ExecKernelApi\Infrastructure\Session\InMemorySessionStore;
use PHPUnit\Framework\TestCase;

final class InMemorySessionStoreTest extends TestCase
{
    public function testSaveAndLoadSession(): void
    {
        $store = new InMemorySessionStore();
        $state = $this->makeState(101, 1);
        $snapshot = new SessionSnapshot('session-1', $state, 'es');

        $store->save($snapshot);

        self::assertTrue($snapshot->sameContent($store->load('session-1')));
        self::assertNotNull($store->load('session-1')->writeVersion);
        self::assertNull($store->load('missing'));
    }

    public function testDeleteRemovesSession(): void
    {
        $state = $this->makeState(202, 2);
        $snapshot = new SessionSnapshot('session-2', $state, 'es');
        $store = new InMemorySessionStore(['session-2' => $snapshot]);

        $store->delete('session-2');

        self::assertNull($store->load('session-2'));
    }

    public function testLoadExpiresSessionsWhenTtlIsReached(): void
    {
        $now = 200;
        $state = $this->makeState(303, 3, 100, 150, 150);
        $snapshot = new SessionSnapshot('session-3', $state, 'es');
        $store = new InMemorySessionStore(
            ['session-3' => $snapshot],
            10,
            static fn (): int => $now,
        );

        self::assertNull($store->load('session-3'));
        self::assertNull($store->load('session-3'));
    }

    public function testLoadAcceptsRecentTransitionAtIdleBoundary(): void
    {
        $now = 200;
        $state = $this->makeState(404, 4, 100, 180, 180);
        $snapshot = new SessionSnapshot('session-4', $state, 'es');
        $store = new InMemorySessionStore(
            ['session-4' => $snapshot],
            50,
            static fn (): int => $now,
        );

        $loaded = $store->load('session-4');

        self::assertTrue($snapshot->sameContent($loaded));
        self::assertNotNull($loaded->writeVersion);
    }

    public function testLoadUsesUpdatedAtForExpiration(): void
    {
        $now = 200;
        $state = $this->makeState(505, 5, 100, 190, 100);
        $snapshot = new SessionSnapshot('session-5', $state, 'es');
        $store = new InMemorySessionStore(
            ['session-5' => $snapshot],
            15,
            static fn (): int => $now,
        );

        $loaded = $store->load('session-5');

        self::assertTrue($snapshot->sameContent($loaded));
        self::assertNotNull($loaded->writeVersion);
    }

    private function makeState(
        int $flowId,
        int $nodeId,
        int $createdAt = 123,
        int $updatedAt = 123,
        int $lastTransitionAt = 123,
    ): SessionState
    {
        return new SessionState(
            ('session-test-' . $flowId),
            $nodeId,
            new Context([]),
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
