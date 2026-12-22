<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** The change needs the version the caller read (If-Match), and none was given. */
final class PreconditionRequired extends DomainError
{
    public function code(): string
    {
        return 'PRECONDITION_REQUIRED';
    }

    public function status(): int
    {
        return 428;
    }
}
