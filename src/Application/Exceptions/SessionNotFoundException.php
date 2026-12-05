<?php

declare(strict_types=1);

namespace ExecKernelApi\Application\Exceptions;

final class SessionNotFoundException extends \RuntimeException
{
    public function __construct(string $message = 'Session not found.')
    {
        parent::__construct($message);
    }
}
