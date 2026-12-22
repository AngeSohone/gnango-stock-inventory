<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Kernel\Error\DomainError;

final class PaymentProviderUnavailable extends DomainError
{
    public function code(): string
    {
        return 'PAYMENT_PROVIDER_UNAVAILABLE';
    }

    public function status(): int
    {
        return 503;
    }
}
