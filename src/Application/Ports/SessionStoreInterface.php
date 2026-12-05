<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Ports;

use ExecKernelApi\Application\Session\SessionSnapshot;

/** Legacy adapter port. A returned void is not a confirmed commit; service checks readback. */
interface SessionStoreInterface
{
    public function save(SessionSnapshot $snapshot): void;

    public function load(string $sessionId): ?SessionSnapshot;

    public function delete(string $sessionId): void;
}
