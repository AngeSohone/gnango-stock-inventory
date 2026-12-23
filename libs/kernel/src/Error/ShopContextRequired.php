<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** A shop route called without the shop context the gateway sets (X-Shop-Id resolved by account). */
final class ShopContextRequired extends DomainError
{
    public function code(): string
    {
        return 'SHOP_CONTEXT_REQUIRED';
    }

    public function status(): int
    {
        return 403;
    }
}
