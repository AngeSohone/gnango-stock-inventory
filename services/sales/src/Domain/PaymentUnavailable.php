<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

final class PaymentUnavailable extends DomainError
{
    public function code(): string
    {
        return 'PAYMENT_UNAVAILABLE';
    }

    public function status(): int
    {
        return 409;
    }
}
