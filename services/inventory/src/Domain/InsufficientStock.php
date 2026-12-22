<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\DomainError;

final class InsufficientStock extends DomainError
{
    public function __construct(private readonly int $available, private readonly int $requested)
    {
        parent::__construct("only {$available} in stock");
    }

    public function code(): string
    {
        return 'INSUFFICIENT_STOCK';
    }

    public function status(): int
    {
        return 409;
    }

    public function details(): array
    {
        return ['available' => $this->available, 'requested' => $this->requested];
    }
}
