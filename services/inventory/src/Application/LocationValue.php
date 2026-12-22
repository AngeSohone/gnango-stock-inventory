<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Money\Money;

final readonly class LocationValue
{
    public function __construct(public string $locationId, public int $lines, public int $onHand, public int $reserved, public ?Money $value)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return ['location_id' => $this->locationId, 'lines' => $this->lines, 'on_hand' => $this->onHand, 'reserved' => $this->reserved, 'value' => $showCost ? $this->value?->toArray() : null];
    }
}
