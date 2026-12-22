<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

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
        public ?string $reference = null,
        public ?string $note = null,
        public ?string $actorId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'variant_id' => $this->variantId,
            'location_id' => $this->locationId,
            'quantity' => $this->quantity,
            'reason' => $this->reason->value,
            'on_hand_after' => $this->onHandAfter,
            'occurred_at' => $this->occurredAt->format(\DATE_ATOM),
            'reference' => $this->reference,
            'note' => $this->note,
        ];
    }
}
