<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Money\Money;

/** Where a variant's stock came from: its supply receptions grouped by provider (null: supplies recorded without one). */
final readonly class Provenance
{
    public function __construct(
        public ?string $providerId,
        public int $quantityReceived,
        public int $receptions,
        public \DateTimeImmutable $firstReceivedAt,
        public \DateTimeImmutable $lastReceivedAt,
        public ?Money $lastUnitCost,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'provider_id' => $this->providerId,
            'quantity_received' => $this->quantityReceived,
            'receptions' => $this->receptions,
            'first_received_at' => $this->firstReceivedAt->format(\DATE_ATOM),
            'last_received_at' => $this->lastReceivedAt->format(\DATE_ATOM),
            'last_unit_cost' => $showCost ? $this->lastUnitCost?->toArray() : null,
        ];
    }
}
