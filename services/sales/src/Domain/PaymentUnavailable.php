<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** The shop cannot take this payment (no provider, no approved account, not offered). */
final class PaymentUnavailable extends DomainError
{
    public function code(): string
    {
        return 'PAYMENT_UNAVAILABLE';
    }

    public function status(): int
    {
        return 422;
    }
}
