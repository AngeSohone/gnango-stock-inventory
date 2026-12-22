<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

final readonly class Shortage
{
    public function __construct(public string $variantId, public int $requested, public int $available)
    {
    }
}
