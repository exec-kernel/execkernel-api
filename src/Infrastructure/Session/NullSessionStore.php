<?php

declare(strict_types=1);

namespace ExecKernelApi\Infrastructure\Session;

use ExecKernelApi\Application\Ports\StatelessSessionStoreInterface;
use ExecKernelApi\Application\Session\SessionSnapshot;

final class NullSessionStore implements StatelessSessionStoreInterface
{
    public function save(SessionSnapshot $snapshot): void
    {
    }

    public function load(string $sessionId): ?SessionSnapshot
    {
        return null;
    }

    public function delete(string $sessionId): void
    {
    }
}
