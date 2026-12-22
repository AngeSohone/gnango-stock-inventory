<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

final class InvalidOrderState extends DomainError
{
    public function code(): string
    {
        return 'INVALID_ORDER_STATE';
    }

    public function status(): int
    {
        return 409;
    }
}
