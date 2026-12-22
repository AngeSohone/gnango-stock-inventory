<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** Someone else changed the thing since it was read: read it again. */
final class VersionConflict extends DomainError
{
    public function code(): string
    {
        return 'VERSION_CONFLICT';
    }

    public function status(): int
    {
        return 409;
    }
}
