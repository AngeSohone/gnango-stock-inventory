<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** It already exists. */
final class AlreadyExists extends DomainError
{
    public function code(): string
    {
        return 'ALREADY_EXISTS';
    }

    public function status(): int
    {
        return 409;
    }
}
