<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

final readonly class ReservationLine
{
    public function __construct(public string $variantId, public string $locationId, public int $quantity)
    {
    }
}
