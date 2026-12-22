<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** It already exists. A more precise code and the id of the existing thing can be given. */
final class AlreadyExists extends DomainError
{
    /** @param array<string, scalar|null> $extra */
    public function __construct(string $message, private readonly string $errorCode = 'ALREADY_EXISTS', private readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return 409;
    }

    public function details(): array
    {
        return $this->extra;
    }
}
