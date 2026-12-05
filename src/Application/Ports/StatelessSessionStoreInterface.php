<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Ports;

/** Explicit opt-in to no persistence; never a fallback on a failed store operation. */
interface StatelessSessionStoreInterface extends SessionStoreInterface
{
}
