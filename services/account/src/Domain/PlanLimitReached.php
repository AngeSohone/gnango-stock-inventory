<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

final class PlanLimitReached extends DomainError
{
    public function code(): string
    {
        return 'PLAN_LIMIT_REACHED';
    }

    public function status(): int
    {
        return 402;
    }
}
