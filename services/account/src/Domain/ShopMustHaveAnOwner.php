<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

final class ShopMustHaveAnOwner extends DomainError
{
    public function code(): string
    {
        return 'SHOP_MUST_HAVE_AN_OWNER';
    }
}
