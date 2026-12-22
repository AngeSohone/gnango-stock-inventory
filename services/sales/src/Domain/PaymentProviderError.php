<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** The payment provider is unreachable or refused: the customer can try again. */
final class PaymentProviderError extends DomainError
{
    public function code(): string
    {
        return 'PAYMENT_PROVIDER_ERROR';
    }

    public function status(): int
    {
        return 502;
    }
}
