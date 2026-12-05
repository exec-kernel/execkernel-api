<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Ports;

use ExecKernelApi\Application\Session\SessionSnapshot;

/** Atomic conditional mutation capability. Return only a confirmed committed snapshot. */
interface ConditionalSessionStoreInterface extends SessionStoreInterface
{
    public function createIfAbsent(SessionSnapshot $snapshot): SessionSnapshot;

    public function saveIfUnchanged(SessionSnapshot $expected, SessionSnapshot $snapshot): SessionSnapshot;
}
