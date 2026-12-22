<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

final class PaymentFailed extends DomainError
{
    public function code(): string
    {
        return 'PAYMENT_FAILED';
    }
}
