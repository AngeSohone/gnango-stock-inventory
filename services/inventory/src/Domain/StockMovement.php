<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

/** One line of the stock journal: never edited, never deleted. */
final readonly class StockMovement
{
    public function __construct(
        public string $id,
        public string $shopId,
        public string $variantId,
        public string $locationId,
        public int $quantity,
        public MovementReason $reason,
        public int $onHandAfter,
        public \DateTimeImmutable $occurredAt,
        public ?Money $unitCost = null,
        public ?string $reference = null,
        public ?string $note = null,
        public ?string $actorId = null,
        public ?string $providerId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'id' => $this->id,
            'variant_id' => $this->variantId,
            'location_id' => $this->locationId,
            'quantity' => $this->quantity,
            'reason' => $this->reason->value,
            'on_hand_after' => $this->onHandAfter,
            'occurred_at' => $this->occurredAt->format(\DATE_ATOM),
            'unit_cost' => $showCost ? $this->unitCost?->toArray() : null,
            'reference' => $this->reference,
            'note' => $this->note,
            'actor_id' => $this->actorId,
            'provider_id' => $this->providerId,
        ];
    }
}
