<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** The thing does not exist (or belongs to another shop). */
final class NotFound extends DomainError
{
    public function code(): string
    {
        return 'NOT_FOUND';
    }

    public function status(): int
    {
        return 404;
    }
}
