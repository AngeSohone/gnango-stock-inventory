<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** The order (or its payment) is not in a state that allows this. */
final class InvalidOrderState extends DomainError
{
    /** @param array<string, scalar|null> $details */
    public function __construct(string $message, private readonly array $details = [], private readonly string $errorCode = 'INVALID_ORDER_STATE')
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return 422;
    }

    public function details(): array
    {
        return $this->details;
    }
}
