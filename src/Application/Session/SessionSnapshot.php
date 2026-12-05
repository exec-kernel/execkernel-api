<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Session;

use ExecKernel\Domain\Session\SessionState;
use ExecKernel\SessionStore\SessionStatePersistenceSerializer;

final class SessionSnapshot
{
    public function __construct(
        public readonly string $sessionId,
        public readonly SessionState $state,
        public readonly string $lang,
        /** Opaque store generation, not a cryptographic signature or HTTP field. */
        public readonly ?string $writeVersion = null,
    ) {
    }

    public function sameContent(self $other): bool
    {
        $codec = new SessionStatePersistenceSerializer();
        return $this->sessionId === $other->sessionId
            && $this->lang === $other->lang
            && $codec->encode($this->state->toArray()) === $codec->encode($other->state->toArray());
    }

    public function withWriteVersion(string $version): self
    {
        return new self($this->sessionId, $this->state, $this->lang, $version);
    }
}
