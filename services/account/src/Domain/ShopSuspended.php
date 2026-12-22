<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

/** The plan expired or an administrator suspended the shop: only its billing stays reachable. */
final class ShopSuspended extends DomainError
{
    public function code(): string
    {
        return 'SHOP_SUSPENDED';
    }

    public function status(): int
    {
        return 403;
    }
}
