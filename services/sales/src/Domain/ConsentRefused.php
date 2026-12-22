<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

final class ConsentRefused extends DomainError
{
    public function code(): string
    {
        return 'CONSENT_REFUSED';
    }

    public function status(): int
    {
        return 409;
    }
}
