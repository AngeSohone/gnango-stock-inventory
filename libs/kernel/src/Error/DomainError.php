<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** A business rule was broken. `code()` is the stable machine-readable code; `status()` the HTTP status. */
abstract class DomainError extends \DomainException
{
    abstract public function code(): string;

    public function status(): int
    {
        return 422;
    }

    /** @return array<string, scalar|null> */
    public function details(): array
    {
        return [];
    }
}
