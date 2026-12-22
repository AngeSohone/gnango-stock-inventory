<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** The caller's role lacks the permission. */
final class PermissionDenied extends DomainError
{
    public function code(): string
    {
        return 'PERMISSION_DENIED';
    }

    public function status(): int
    {
        return 403;
    }
}
